<?php

declare(strict_types=1);

namespace App\Command\Register;

use App\Command\LockingCommand;
use App\Service\Register\Member as MemberService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Scheduler\Attribute\AsCronTask;

#[AsCommand(
    name: 'database:prospective-members:delete-expired',
    description: 'Delete prospective members whose Checkout Session has expired or failed.',
)]
#[AsCronTask(
    expression: '0 2 * * *',
    transports: 'gdpr',
)]
class DeleteExpiredProspectiveMembersCommand extends LockingCommand
{
    public function __construct(private readonly MemberService $memberService)
    {
        parent::__construct();
    }

    protected function executeExclusively(
        InputInterface $input,
        OutputInterface $output,
    ): int {
        $output->writeln('Deleting expired prospective members...');
        $this->memberService->removeExpiredProspectiveMembers();

        return Command::SUCCESS;
    }
}
