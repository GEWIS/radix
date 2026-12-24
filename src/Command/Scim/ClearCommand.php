<?php

declare(strict_types=1);

namespace App\Command\Scim;

use App\Service\Scim\AuthentikEndpoint;
use App\Service\Scim\ScimClientInterface;
use App\Service\Scim\ScimGroupKey;
use App\Service\Scim\UserScimMapper;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\When;

use function in_array;
use function sprintf;

/**
 * Deletes the users and groups the sync manages from the SCIM source, so a re-seed starts from
 * an empty source. `make seed` calls it; only the objects matching the sync's own scheme are
 * touched (the accounts are the m-number users, the groups the ones with a radix external id),
 * so the source's own admin and service account survive.
 *
 * Deletion is the hard delete the pinned source performs. The SCIM ids are stored on the entities they
 * identify: `make seed` drops the schemas with them, and after a standalone run an id whose
 * remote object is gone is cleared on that object's next push.
 *
 * The command is only registered under dev and test, so it does not exist in a production container.
 */
#[When(env: 'dev')]
#[When(env: 'test')]
#[AsCommand(
    name: 'app:scim:clear',
    description: 'Delete the users and groups the SCIM sync manages from the source (development).',
)]
final class ClearCommand extends Command
{
    public function __construct(
        private readonly ScimClientInterface $client,
        private readonly AuthentikEndpoint $endpoint,
        #[Autowire(param: 'kernel.environment')]
        private readonly string $kernelEnvironment,
    ) {
        parent::__construct();
    }

    protected function execute(
        InputInterface $input,
        OutputInterface $output,
    ): int {
        if (
            !in_array(
                $this->kernelEnvironment,
                [
                    'dev',
                    'test',
                ],
                true,
            )
        ) {
            $output->writeln('<error>The SCIM source is only cleared under APP_ENV=dev or APP_ENV=test.</error>');

            return Command::FAILURE;
        }

        if (!$this->endpoint->isAllowedDevelopmentHost()) {
            $output->writeln(sprintf(
                '<error>The SCIM source is only cleared on a development or test host, not "%s".</error>',
                $this->endpoint->host(),
            ));

            return Command::FAILURE;
        }

        // The lists are collected before anything is deleted: the source's list walk pages by
        // offset, and deleting during the walk shifts the pages it serves, which breaks the walk.
        $userIds = [];
        foreach ($this->client->listUsers() as $user) {
            if (
                null === $user->remoteId
                || !UserScimMapper::isSyncUserName(
                    (string) $user->userName,
                )
            ) {
                continue;
            }

            $userIds[] = $user->remoteId;
        }

        $users = 0;
        foreach ($userIds as $remoteId) {
            $this->client->deleteUser($remoteId);
            ++$users;
        }

        $groupIds = [];
        foreach ($this->client->listGroups() as $group) {
            if (
                null === $group->remoteId
                || !ScimGroupKey::isOurs((string) $group->externalId)
            ) {
                continue;
            }

            $groupIds[] = $group->remoteId;
        }

        $groups = 0;
        foreach ($groupIds as $remoteId) {
            $this->client->deleteGroup($remoteId);
            ++$groups;
        }

        $output->writeln(sprintf(
            'Deleted %d users and %d groups from the SCIM source.',
            $users,
            $groups,
        ));

        return Command::SUCCESS;
    }
}
