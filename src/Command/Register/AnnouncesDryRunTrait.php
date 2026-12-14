<?php

declare(strict_types=1);

namespace App\Command\Register;

use Symfony\Component\Console\Output\OutputInterface;

/**
 * The dry-run announcement the mailing-list commands make when they are not run with -f: the run changes nothing,
 * so the announcement says so and raises the verbosity far enough to show every pending change.
 */
trait AnnouncesDryRunTrait
{
    private function announceDryRun(OutputInterface $output): void
    {
        $output->writeln('<info>NOTE</info>: Not using <info>-f</info>, assuming dry-run.');
        $output->setVerbosity(OutputInterface::VERBOSITY_DEBUG);
        $output->writeln(
            'Implying <info>-vvv</info>, displaying all pending changes',
            OutputInterface::VERBOSITY_VERBOSE,
        );
    }
}
