<?php

declare(strict_types=1);

namespace App\Command\Scim;

use App\Service\Scim\ScimSyncCoordinator;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Runs a full SCIM sweep synchronously, creating every missing account first and pushing each
 * group once. `make seed` uses it so a fresh development stack is ready before the command
 * returns.
 */
#[AsCommand(
    name: 'app:scim:sync',
    description: 'Push every account and group to the SCIM source synchronously.',
)]
final class SyncCommand extends Command
{
    public function __construct(
        private readonly ScimSyncCoordinator $coordinator,
    ) {
        parent::__construct();
    }

    protected function execute(
        InputInterface $input,
        OutputInterface $output,
    ): int {
        $this->coordinator->sweep(false);

        $output->writeln('The SCIM source is in sync.');

        return Command::SUCCESS;
    }
}
