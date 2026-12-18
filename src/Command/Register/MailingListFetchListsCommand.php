<?php

declare(strict_types=1);

namespace App\Command\Register;

use App\Command\LockingCommand;
use App\Service\Register\ListmonkService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Scheduler\Attribute\AsCronTask;

#[AsCommand(
    name: 'database:mailinglist:fetch',
    description: 'Fetch mailing lists from listmonk and store references in the register.',
)]
#[AsCronTask(
    expression: '50 * * * *',
    transports: 'maintenance',
)]
class MailingListFetchListsCommand extends LockingCommand
{
    public function __construct(
        private readonly ListmonkService $listmonkService,
    ) {
        parent::__construct();
    }

    protected function executeExclusively(
        InputInterface $input,
        OutputInterface $output,
    ): int {
        $output->writeln('Fetching mailing lists from listmonk:');
        $this->listmonkService->fetchMailingLists();

        return Command::SUCCESS;
    }
}
