<?php

declare(strict_types=1);

namespace App\Command\User;

use App\Command\LockingCommand;
use App\Entity\Association\AssociationYear;
use App\Entity\User\Enums\SecurityEventType;
use App\Entity\User\User;
use App\Service\User\SecurityEventLogger;
use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Override;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Scheduler\Attribute\AsCronTask;
use Throwable;

use function sprintf;

#[AsCommand(
    name: 'app:users:force-relogin',
    description: 'Refresh the relogin timestamp for users so remember-me cookies become invalid.',
)]
#[AsCronTask(
    expression: '0 6 1 7 *',
    transports: 'cron',
)]
final class ForceReloginUsersCommand extends LockingCommand
{
    public function __construct(
        #[Autowire(service: 'doctrine.orm.application_entity_manager')]
        private readonly EntityManagerInterface $entityManager,
        private readonly LoggerInterface $logger,
        private readonly SecurityEventLogger $securityEvents,
    ) {
        parent::__construct();
    }

    #[Override]
    protected function configure(): void
    {
        $this->addArgument(
            'date',
            InputArgument::OPTIONAL,
            'The relogin date/time (defaults to 1 July of current year at 00:00)',
        );
    }

    protected function executeExclusively(
        InputInterface $input,
        OutputInterface $output,
    ): int {
        $io = new SymfonyStyle(
            $input,
            $output,
        );
        $dateArg = $input->getArgument('date');
        $forceReloginAt = $this->parseDate($dateArg);

        if (null === $forceReloginAt) {
            $message = sprintf(
                'Invalid date format: "%s"',
                $dateArg ?? '',
            );
            $this->logger->error($message);
            $io->error($message);

            return Command::INVALID;
        }

        $message = sprintf(
            'Updating forceReloginAt for users at %s.',
            $forceReloginAt->format(DateTimeImmutable::ATOM),
        );
        $this->logger->info($message);

        $updated = $this->runUpdate(
            User::class,
            $forceReloginAt,
        );

        // One row for the run rather than one per account: this is a single administrative act, and a row per member
        // would put tens of thousands of them in the table for something none of them did.
        $this->securityEvents->record(
            SecurityEventType::ReloginForced,
            null,
            'main',
            [
                'accounts' => $updated,
                'forceReloginAt' => $forceReloginAt->format(DateTimeImmutable::ATOM),
            ],
        );

        $message = sprintf(
            'Updated forceReloginAt for %d users.',
            $updated,
        );
        $this->logger->info($message);
        $io->success($message);

        return Command::SUCCESS;
    }

    private function parseDate(?string $dateStr): ?DateTimeImmutable
    {
        if (null === $dateStr) {
            return AssociationYear::fromDate(new DateTimeImmutable())->getStartDate();
        }

        try {
            return new DateTimeImmutable($dateStr);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param class-string $entityClass
     */
    private function runUpdate(
        string $entityClass,
        DateTimeImmutable $forceReloginAt,
    ): int {
        return (int) $this->entityManager->createQueryBuilder()
            ->update(
                $entityClass,
                'u',
            )
            ->set(
                'u.forceReloginAt',
                ':forceReloginAt',
            )
            ->setParameter(
                'forceReloginAt',
                $forceReloginAt,
                Types::DATETIME_IMMUTABLE,
            )
            ->getQuery()
            ->execute();
    }
}
