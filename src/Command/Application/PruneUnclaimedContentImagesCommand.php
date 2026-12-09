<?php

declare(strict_types=1);

namespace App\Command\Application;

use App\Command\HoldsRunLockTrait;
use App\Service\Career\CompanyContentImageStore;
use App\Service\Frontpage\PageImageStore;
use DateTimeImmutable;
use Override;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Scheduler\Attribute\AsCronTask;

use function sprintf;

/**
 * Every arrival at a create form gets a run of its own, so what was uploaded to an abandoned one would never be
 * claimed and would remain in storage forever. A day is longer than a run lasts, which is as long as the form is
 * open.
 */
#[AsCommand(
    name: 'app:content-images:prune-unclaimed',
    description: 'Throw away the images uploaded for pages and companies that were never created.',
)]
#[AsCronTask(
    expression: '15 4 * * *',
    transports: 'maintenance',
)]
final class PruneUnclaimedContentImagesCommand extends Command
{
    use HoldsRunLockTrait;

    public function __construct(
        private readonly PageImageStore $pageImageStore,
        private readonly CompanyContentImageStore $companyContentImageStore,
        private readonly LoggerInterface $logger,
    ) {
        parent::__construct();
    }

    #[Override]
    protected function execute(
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

    private function executeExclusively(
        InputInterface $input,
        OutputInterface $output,
    ): int {
        $io = new SymfonyStyle(
            $input,
            $output,
        );

        $before = new DateTimeImmutable(
            '-1 day',
        );

        $pruned = $this->pageImageStore->prune(
            $before,
        ) + $this->companyContentImageStore->prune(
            $before,
        );

        $message = sprintf(
            'Threw away %d image(s) uploaded for pages or companies that were never created.',
            $pruned,
        );

        $this->logger->info($message);
        $io->success($message);

        return Command::SUCCESS;
    }
}
