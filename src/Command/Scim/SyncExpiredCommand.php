<?php

declare(strict_types=1);

namespace App\Command\Scim;

use App\Command\LockingCommand;
use App\Repository\Association\MemberRepository;
use App\Service\Scim\ScimSyncDispatcher;
use Override;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Scheduler\Attribute\AsCronTask;

use function count;
use function sprintf;

/**
 * Pushes the expiry transition as soon as the date passes. A membership expires with the clock,
 * not with a register write, so nothing else dispatches a sync for it; the nightly
 * reconciliation remains the recovery path.
 */
#[AsCommand(
    name: 'app:scim:sync-expired',
    description: 'Queue SCIM syncs for members whose expiration has passed since their last push.',
)]
#[AsCronTask(
    expression: '5 0 * * *',
    transports: 'cron',
)]
final class SyncExpiredCommand extends LockingCommand
{
    public function __construct(
        private readonly MemberRepository $memberRepository,
        private readonly ScimSyncDispatcher $scimSync,
    ) {
        parent::__construct();
    }

    #[Override]
    protected function executeExclusively(
        InputInterface $input,
        OutputInterface $output,
    ): int {
        $members = $this->memberRepository->findExpiredSinceLastSync();
        foreach ($members as $member) {
            $this->scimSync->memberChanged(
                $member->lidnr,
                $this->scimSync->refsForMember($member->lidnr),
            );
        }

        $count = count($members);
        $output->writeln(sprintf(
            'Queued %d expired member sync%s.',
            $count,
            1 === $count ? '' : 's',
        ));

        return Command::SUCCESS;
    }
}
