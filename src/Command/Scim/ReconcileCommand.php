<?php

declare(strict_types=1);

namespace App\Command\Scim;

use App\Command\LockingCommand;
use App\Entity\Association\Member;
use App\Repository\Association\MemberRepository;
use App\Repository\User\GroupRepository;
use App\Service\Scim\ScimClientInterface;
use App\Service\Scim\ScimGroup;
use App\Service\Scim\ScimGroupOrphans;
use App\Service\Scim\ScimGroupResolver;
use App\Service\Scim\ScimSyncCoordinator;
use App\Util\ConsoleText;
use Override;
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
 * Brings the SCIM source in line with the local state and removes accounts of deleted members.
 * Both listings are read once and compared against the desired state: unchanged objects cause
 * no HTTP write or local database update, while out-of-band changes in Authentik are still
 * repaired. It runs nightly as the recovery path.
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

    #[Override]
    protected function runLockTtl(): float
    {
        // A full reconciliation can run for hours at association scale; the default console
        // lock TTL would expire while the command is still working.
        return 21_600.0;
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
            $remoteUsers = [];
            foreach ($this->client->listUsers() as $user) {
                $remoteUsers[] = $user;
            }

            $userResult = $this->coordinator->reconcileUsers(
                $members,
                $remoteUsers,
                $dryRun,
            );
            $this->reportGoneAccounts(
                $output,
                $userResult['goneAccounts'],
                $dryRun,
            );
            $deleted = $userResult['deleted'];
            if (0 !== $deleted) {
                $this->logger->info(
                    'SCIM reconciliation deleted {count} account(s) of members the register no longer contains.',
                    ['count' => $deleted],
                );
            }

            unset($members, $remoteUsers);
        }

        if (
            in_array(
                'group',
                $types,
                true,
            )
        ) {
            $remoteGroups = [];
            foreach ($this->client->listGroups() as $group) {
                $remoteGroups[] = $group;
            }

            $sourceKeys = $this->groupSourceKeys();
            $pushedGroups = count($sourceKeys);
            if (!$dryRun) {
                $this->coordinator->reconcileGroups(
                    $remoteGroups,
                    true,
                );
            }

            $orphans = $this->reconcileGroups(
                $output,
                $remoteGroups,
            );
            unset($remoteGroups);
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
     * @param list<string> $goneAccounts
     */
    private function reportGoneAccounts(
        OutputInterface $output,
        array $goneAccounts,
        bool $dryRun,
    ): void {
        foreach ($goneAccounts as $userName) {
            $output->writeln(sprintf(
                '    account %s: the member is no longer in the register; %s',
                $userName,
                $dryRun ? 'the account would be deleted' : 'the account is deleted',
            ));
        }
    }

    /**
     * Reports the remote groups that are ours by identifier but belong to no local group: a
     * custom group deleted through the administration, or a derived group whose source key no
     * longer resolves.
     * They are left untouched: a SCIM DELETE removes the underlying Authentik object, and group
     * correlation is tenant-wide, so a delete can destroy a group radix does not own.
     *
     * @param list<ScimGroup> $remoteGroups
     *
     * @return list<string> the orphaned external identifiers
     */
    private function reconcileGroups(
        OutputInterface $output,
        array $remoteGroups,
    ): array {
        $orphans = [];
        foreach ($this->groupOrphans->find($remoteGroups) as $group) {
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
