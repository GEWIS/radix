<?php

declare(strict_types=1);

namespace App\Command;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Command\LockableTrait;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Contracts\Service\Attribute\Required;

/**
 * Has a lock for the length of a scheduled command's run, so two runs of it never overlap.
 *
 * Work goes onto transports with several consumers, so two runs of the same command can overlap (an hourly mailing
 * list sync that takes over an hour would push membership diffs at Listmonk twice over); the exclusion has to be
 * stated rather than inherited from a one-worker-per-schedule topology.
 *
 * A run that finds the lock taken reports success. Every command here recomputes what the previous run would have
 * done, so the running one also covers this due time, and failing would add a message to `failed` for a schedule
 * that is working correctly.
 */
trait HasRunLockTrait
{
    use LockableTrait;

    /**
     * {@see LockableTrait} builds its own factory over a `flock`, which cannot see the other container this lock
     * exists to exclude. Injected by setter so a command keeps its own constructor.
     */
    #[Required]
    public function setRunLockFactory(LockFactory $lockFactory): void
    {
        $this->lockFactory = $lockFactory;
    }

    /**
     * The maximum expected run duration for the command lock. Long-running commands override
     * this, because the default only protects a short console command.
     */
    protected function runLockTtl(): ?float
    {
        return 300.0;
    }

    /**
     * @param callable(): int $run
     */
    private function runExclusively(
        OutputInterface $output,
        callable $run,
    ): int {
        if (
            !$this->lock(
                null,
                false,
                $this->runLockTtl(),
            )
        ) {
            $output->writeln('Another run of this command is still in flight, standing down.');

            return Command::SUCCESS;
        }

        try {
            return $run();
        } finally {
            $this->release();
        }
    }
}
