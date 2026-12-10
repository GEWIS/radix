<?php

declare(strict_types=1);

namespace App\Command\Scim;

use App\Command\LockingCommand;
use App\Entity\Association\Member;
use App\Exception\Scim\ScimException;
use App\Repository\Association\MemberRepository;
use App\Repository\User\GroupRepository;
use App\Service\Scim\ScimClientInterface;
use App\Service\Scim\ScimGroupOrphans;
use App\Service\Scim\ScimGroupResolver;
use App\Service\Scim\ScimSyncCoordinator;
use App\Service\Scim\UserScimMapper;
use App\Util\ConsoleText;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Scheduler\Attribute\AsCronTask;

use function array_diff;
use function array_filter;
use function array_slice;
use function array_unique;
use function array_values;
use function count;
use function implode;
use function in_array;
use function sprintf;

/**
 * Brings the SCIM source in line with the local state, unconditionally: every projected member
 * and every group is pushed, and accounts of deleted members are removed. The full push ignores
 * the content hashes, because no hash can see a change made in Authentik. It runs nightly as the
 * recovery path.
 *
 * Accounts whose member is deleted or gone are removed from the source's own listing, because a
 * hard-deleted member leaves no projection row to carry the SCIM id. An object that is ours by
 * scheme or identifier but has no local row is reported as an orphan for groups only: deleting a
 * group can destroy a group radix does not own, while a user object is the member's own account.
 */
#[AsCommand(
    name: 'app:scim:reconcile',
    description: 'Push every user and group, and delete accounts of deleted or removed members.',
)]
#[AsCronTask(
    expression: '0 2 * * *',
    transports: 'maintenance',
)]
final class ReconcileCommand extends LockingCommand
{
    public function __construct(
        private readonly ScimClientInterface $client,
        private readonly MemberRepository $memberRepository,
        private readonly GroupRepository $groupRepository,
        private readonly ScimGroupResolver $groupResolver,
        private readonly ScimGroupOrphans $groupOrphans,
        private readonly ScimSyncCoordinator $coordinator,
        private readonly LoggerInterface $logger,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption(
                'dry-run',
                null,
                InputOption::VALUE_NONE,
                'Report what the run would do without dispatching or patching.',
            )
            ->addOption(
                'type',
                null,
                InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY,
                'Limit the run to a kind of object',
                [
                    'user',
                    'group',
                ],
            );
    }

    protected function executeExclusively(
        InputInterface $input,
        OutputInterface $output,
    ): int {
        $dryRun = (bool) $input->getOption('dry-run');
        $types = $input->getOption('type');
        if (
            [] !== array_diff(
                $types,
                [
                    'user',
                    'group',
                ],
            )
        ) {
            $output->writeln('<error>--type may only be "user" and "group".</error>');

            return Command::INVALID;
        }

        $pushedUsers = 0;
        $pushedGroups = 0;
        $deleted = 0;
        $orphans = [];

        if (
            in_array(
                'user',
                $types,
                true,
            )
        ) {
            $members = $this->memberRepository->findAll();
            $pushedUsers = count(array_filter(
                $members,
                static fn (Member $member): bool => !$member->deleted,
            ));
            if (!$dryRun) {
                $this->coordinator->sweepUsers(true);
            }

            $deleted = $this->reconcileUsers(
                $members,
                $dryRun,
                $output,
            );
        }

        if (
            in_array(
                'group',
                $types,
                true,
            )
        ) {
            $sourceKeys = $this->groupSourceKeys();
            $pushedGroups = count($sourceKeys);
            if (!$dryRun) {
                $this->coordinator->sweepGroups(true);
            }

            $orphans = $this->reconcileGroups($output);
        }

        $this->reportOrphans(
            $output,
            $orphans,
        );

        $output->writeln($this->summaryLine(
            $pushedUsers,
            $pushedGroups,
            $deleted,
            $dryRun,
        ));

        return Command::SUCCESS;
    }

    /**
     * Deletes the accounts of members the register deleted or no longer contains, from the
     * source's own listing: the user name follows the sync scheme and the membership number is
     * not a non-deleted member. Every such account is deleted regardless of its active flag,
     * because an inactive account of a former member may still carry data from when it expired.
     *
     * @param list<Member> $members
     */
    private function reconcileUsers(
        array $members,
        bool $dryRun,
        OutputInterface $output,
    ): int {
        $localLidnrs = [];
        foreach ($members as $member) {
            if ($member->deleted) {
                continue;
            }

            $localLidnrs[$member->lidnr] = true;
        }

        $deleted = 0;
        foreach ($this->client->listUsers() as $user) {
            $lidnr = UserScimMapper::lidnrForUserName((string) $user->userName);
            if (
                null === $user->remoteId
                || null === $lidnr
                || isset($localLidnrs[$lidnr])
            ) {
                continue;
            }

            $output->writeln(sprintf(
                '    account %s: the member is no longer in the register; %s',
                (string) $user->userName,
                $dryRun ? 'the account would be deleted' : 'the account is deleted',
            ));
            if ($dryRun) {
                ++$deleted;

                continue;
            }

            try {
                $this->coordinator->deleteUser(
                    $lidnr,
                    $user->remoteId,
                );
            } catch (ScimException $exception) {
                // One unreachable account does not stop the run; the next nightly run retries,
                // because the listing check is the idempotent marker.
                $this->logger->warning(
                    'SCIM reconciliation could not delete {userName}: {reason}',
                    [
                        'userName' => (string) $user->userName,
                        'reason' => $exception->getMessage(),
                    ],
                );

                continue;
            }

            ++$deleted;
        }

        if (0 !== $deleted) {
            $this->logger->info(
                'SCIM reconciliation deleted {count} account(s) of members the register no longer contains.',
                ['count' => $deleted],
            );
        }

        return $deleted;
    }

    /**
     * Reports the remote groups that are ours by identifier but belong to no local group: a
     * custom group deleted through the administration, or a derived group whose source key no
     * longer resolves.
     * They are left untouched: a SCIM DELETE removes the underlying Authentik object, and group
     * correlation is tenant-wide, so a delete can destroy a group radix does not own.
     *
     * @return list<string> the orphaned external identifiers
     */
    private function reconcileGroups(OutputInterface $output): array
    {
        $orphans = [];
        foreach ($this->groupOrphans->find($this->client->listGroups()) as $group) {
            $orphans[] = ConsoleText::printable((string) $group->externalId);
        }

        return $orphans;
    }

    /**
     * The source keys of every derived group the projection has and every custom group the
     * group table stores, without duplicates.
     *
     * @return list<string>
     */
    private function groupSourceKeys(): array
    {
        $keys = $this->groupResolver->allSourceKeys();
        foreach ($this->groupRepository->findAll() as $group) {
            if (null === $group->sourceKey) {
                continue;
            }

            $keys[] = $group->sourceKey;
        }

        return array_values(array_unique($keys));
    }

    /**
     * @param list<string> $orphans
     */
    private function reportOrphans(
        OutputInterface $output,
        array $orphans,
    ): void {
        if ([] === $orphans) {
            return;
        }

        $output->writeln(sprintf(
            'Orphans on the source (left untouched; deletion is a policy decision): %s',
            sprintf(
                '%d: %s',
                count($orphans),
                implode(
                    ', ',
                    array_slice(
                        $orphans,
                        0,
                        20,
                    ),
                ),
            ),
        ));

        $this->logger->warning(
            'SCIM reconciliation found orphans on the source; they are left untouched: {orphans}',
            ['orphans' => $orphans],
        );
    }

    private function summaryLine(
        int $users,
        int $groups,
        int $deleted,
        bool $dryRun,
    ): string {
        $line = sprintf(
            '%s %d user%s and %d group%s.',
            $dryRun ? 'would sync' : 'Synced',
            $users,
            1 === $users ? '' : 's',
            $groups,
            1 === $groups ? '' : 's',
        );

        if (0 === $deleted) {
            return $line;
        }

        return $line . sprintf(
            ' %s %d account%s of member%s the register no longer contains.',
            $dryRun ? 'would delete' : 'Deleted',
            $deleted,
            1 === $deleted ? '' : 's',
            1 === $deleted ? '' : 's',
        );
    }
}
