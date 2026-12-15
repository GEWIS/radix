<?php

declare(strict_types=1);

namespace App\Command\Register;

use App\Command\LockingCommand;
use App\Service\Register\MailingListService;
use Override;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Scheduler\Attribute\AsCronTask;

#[AsCommand(
    name: 'database:mailinglist:maintenance',
    description: 'Do administrative maintenance for unusual situations (expired/hidden members).',
)]
#[AsCronTask(
    expression: '40 2 * * *',
    arguments: '-f -vv',
    transports: 'maintenance',
)]
class MailingListMaintenanceCommand extends LockingCommand
{
    use AnnouncesDryRunTrait;

    private const string OPTION_FORCE = 'force';

    public function __construct(private readonly MailingListService $mailingListService)
    {
        parent::__construct();
    }

    #[Override]
    protected function configure(): void
    {
        $this->addOption(
            self::OPTION_FORCE,
            'f',
            InputOption::VALUE_NONE,
            'Perform updates',
        );
    }

    protected function executeExclusively(
        InputInterface $input,
        OutputInterface $output,
    ): int {
        $dryRun = !$input->getOption(self::OPTION_FORCE);

        if ($dryRun) {
            $this->announceDryRun($output);
        }

        $this->mailingListService->performMaintenance(
            $output,
            $dryRun,
        );

        return Command::SUCCESS;
    }
}
