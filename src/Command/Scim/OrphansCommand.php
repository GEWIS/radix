<?php

declare(strict_types=1);

namespace App\Command\Scim;

use App\Service\Scim\ScimClientInterface;
use App\Service\Scim\ScimGroupOrphans;
use App\Util\ConsoleText;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

use function count;
use function sprintf;

/**
 * Lists the group objects on the SCIM source that are ours by external identifier but have no
 * local group, and removes them with --delete. Reconcile leaves them alone because a SCIM DELETE
 * can remove an Authentik object radix does not own; once a custom group's deletion already
 * deletes its remote object, the ones left are historical or externally changed leftovers.
 */
#[AsCommand(
    name: 'app:scim:orphans',
    description: 'List SCIM group objects that no local group produces, and remove them with --delete.',
)]
final class OrphansCommand extends Command
{
    public function __construct(
        private readonly ScimClientInterface $client,
        private readonly ScimGroupOrphans $orphans,
        private readonly LoggerInterface $logger,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption(
            'delete',
            null,
            InputOption::VALUE_NONE,
            'Delete the orphaned group objects from the SCIM source.',
        );
    }

    protected function execute(
        InputInterface $input,
        OutputInterface $output,
    ): int {
        $orphans = $this->orphans->find($this->client->listGroups());

        if ([] === $orphans) {
            $output->writeln('No orphaned SCIM groups.');

            return Command::SUCCESS;
        }

        $delete = (bool) $input->getOption('delete');
        $deleted = 0;
        foreach ($orphans as $group) {
            $line = sprintf(
                '%s %s',
                ConsoleText::printable((string) $group->externalId),
                ConsoleText::printable((string) $group->displayName),
            );
            if (!$delete) {
                $output->writeln($line);

                continue;
            }

            $this->client->deleteGroup((string) $group->remoteId);
            ++$deleted;
            $this->logger->info(
                'Deleted orphaned SCIM group {externalId} ({displayName}).',
                [
                    'externalId' => (string) $group->externalId,
                    'displayName' => (string) $group->displayName,
                ],
            );
            $output->writeln('Deleted ' . $line);
        }

        $output->writeln(sprintf(
            '%d orphaned group%s%s.',
            count($orphans),
            1 === count($orphans) ? '' : 's',
            $delete ? sprintf(
                ', %d deleted',
                $deleted,
            ) : '; rerun with --delete to remove them',
        ));

        return Command::SUCCESS;
    }
}
