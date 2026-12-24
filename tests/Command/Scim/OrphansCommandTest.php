<?php

declare(strict_types=1);

namespace App\Tests\Command\Scim;

use App\Command\Scim\OrphansCommand;
use App\Service\Scim\ScimGroup;
use App\Service\Scim\ScimGroupOrphans;
use App\Tests\Integration\DatabaseTestCase;
use App\Tests\MessageHandler\Scim\FakeScimClient;
use PHPUnit\Framework\Attributes\CoversClass;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Tester\CommandTester;

#[CoversClass(OrphansCommand::class)]
final class OrphansCommandTest extends DatabaseTestCase
{
    public function testItListsAndDeletesOnlyOrphanedManagedGroups(): void
    {
        $client = new FakeScimClient();
        $client->listedGroups = [
            new ScimGroup(
                displayName: 'Leftover',
                externalId: 'GROUP:99999',
                remoteId: 'group-leftover',
            ),
            new ScimGroup(
                displayName: 'Native',
                externalId: 'native-group',
                remoteId: 'group-native',
            ),
        ];

        $container = self::getContainer();
        $command = new OrphansCommand(
            $client,
            $container->get(ScimGroupOrphans::class),
            self::createStub(LoggerInterface::class),
        );

        $tester = new CommandTester($command);
        $tester->execute([]);
        self::assertStringContainsString(
            'GROUP:99999 Leftover',
            $tester->getDisplay(),
        );
        self::assertStringContainsString(
            'rerun with --delete',
            $tester->getDisplay(),
        );
        self::assertSame(
            [],
            $client->deletedGroups,
        );

        $tester->execute(['--delete' => true]);
        self::assertSame(
            ['group-leftover'],
            $client->deletedGroups,
        );
        self::assertStringContainsString(
            'Deleted GROUP:99999 Leftover',
            $tester->getDisplay(),
        );
        self::assertStringNotContainsString(
            'native-group',
            $tester->getDisplay(),
        );
    }
}
