<?php

declare(strict_types=1);

namespace App\Command;

use Override;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * A command that has the run lock for the length of its run, so two runs of it never overlap.
 *
 * HasRunLockTrait states why the exclusion has to be explicit; every locking command extends this class, so a
 * command cannot run without the lock. Subclasses state their work in executeExclusively, which runs inside the
 * lock.
 */
abstract class LockingCommand extends Command
{
    use HasRunLockTrait;

    #[Override]
    final protected function execute(
        InputInterface $input,
        OutputInterface $output,
    ): int {
        return $this->runExclusively(
            $output,
            fn (): int => $this->executeExclusively(
                $input,
                $output,
            ),
        );
    }

    abstract protected function executeExclusively(
        InputInterface $input,
        OutputInterface $output,
    ): int;
}
