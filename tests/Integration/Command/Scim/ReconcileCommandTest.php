<?php

declare(strict_types=1);

namespace App\Tests\Integration\Command\Scim;

use App\Command\Scim\ReconcileCommand;
use App\Entity\Association\Body;
use App\Entity\Association\Member;
use App\Entity\User\Group;
use App\Exception\Scim\ScimException;
use App\Repository\Association\BodyRepository;
use App\Repository\Association\MemberRepository;
use App\Repository\User\GroupRepository;
use App\Service\Scim\GroupScimMapper;
use App\Service\Scim\ScimGroup;
use App\Service\Scim\ScimGroupCatalog;
use App\Service\Scim\ScimGroupKey;
use App\Service\Scim\ScimGroupMembership;
use App\Service\Scim\ScimGroupOrphans;
use App\Service\Scim\ScimGroupResolver;
use App\Service\Scim\ScimMemberGroups;
use App\Service\Scim\ScimObjectLock;
use App\Service\Scim\ScimSyncCoordinator;
use App\Service\Scim\ScimUser;
use App\Service\Scim\UserScimMapper;
use App\Service\Scim\UserScimSource;
use App\Tests\Integration\DatabaseTestCase;
use App\Tests\MessageHandler\Scim\FakeScimClient;
use App\Tests\Support\BuildsScimAdministration;
use PHPUnit\Framework\Attributes\CoversClass;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

use function array_filter;
use function array_map;
use function array_pop;
use function array_unique;
use function count;
use function is_array;

/**
 * `app:scim:reconcile` reconciles every user and group against the source listing, deletes the
 * accounts of members the register deleted or no longer contains, and reports group orphans it
 * never deletes.
 */
#[CoversClass(ReconcileCommand::class)]
final class ReconcileCommandTest extends DatabaseTestCase
{
    use BuildsScimAdministration;

    private FakeScimClient $client;
    private LoggerInterface $logger;
    private ReconcileCommand $command;
    private ScimGroupResolver $groupResolver;
    private LockFactory $lockFactory;
    private string $display = '';

    protected function setUp(): void
    {
        parent::setUp();

        $this->client = new FakeScimClient();
        $this->logger = self::createStub(LoggerInterface::class);
        $this->display = '';
        $this->groupResolver = self::getContainer()->get(ScimGroupResolver::class);
        $this->lockFactory = new LockFactory(new InMemoryStore());
        $this->command = $this->makeCommand();
    }

    public function testItSyncsEveryMemberAndGroup(): void
    {
        $this->invoke();

        $members = array_filter(
            self::getContainer()->get(MemberRepository::class)->findAll(),
            static fn (Member $member): bool => !$member->deleted,
        );
        $expectedGroups = $this->groupResolver->allSourceKeys();
        foreach (self::getContainer()->get(GroupRepository::class)->findAll() as $group) {
            if (null === $group->sourceKey) {
                continue;
            }

            $expectedGroups[] = $group->sourceKey;
        }

        self::assertCount(
            count($members),
            $this->client->createdUsers,
        );
        self::assertCount(
            count(array_unique($expectedGroups)),
            $this->client->createdGroups,
        );
        self::assertStringContainsString(
            'Synced ' . count($members) . ' users',
            $this->display,
        );
    }

    public function testAnUnchangedSourceCausesNoWrites(): void
    {
        $this->invoke();
        $this->seedRemoteFromLocal();
        $this->client->reset();

        $this->invoke();

        self::assertSame(
            [],
            $this->client->createdUsers,
        );
        self::assertSame(
            [],
            $this->client->updatedUsers,
        );
        self::assertSame(
            [],
            $this->client->deletedUsers,
        );
        self::assertSame(
            [],
            $this->client->createdGroups,
        );
        self::assertSame(
            [],
            $this->client->updatedGroups,
        );
        self::assertSame(
            [],
            $this->client->patches,
        );
        self::assertSame(
            [],
            $this->client->deletedGroups,
        );
    }

    public function testChangedRemoteGroupMembershipIsPatched(): void
    {
        $this->invoke();
        $this->seedRemoteFromLocal();

        $changed = false;
        foreach ($this->client->listedGroups as $remoteGroup) {
            if ([] === $remoteGroup->memberRemoteIds) {
                continue;
            }

            $memberRemoteIds = $remoteGroup->memberRemoteIds;
            array_pop($memberRemoteIds);
            $this->client->listedGroups = array_map(
                static fn (ScimGroup $group): ScimGroup => $group === $remoteGroup
                    ? new ScimGroup(
                        displayName: $group->displayName,
                        externalId: $group->externalId,
                        memberRemoteIds: $memberRemoteIds,
                        remoteId: $group->remoteId,
                    )
                    : $group,
                $this->client->listedGroups,
            );
            $changed = true;

            break;
        }

        self::assertTrue(
            $changed,
            'The seed must produce a non-empty group.',
        );
        $this->client->reset();

        $this->invoke();

        self::assertSame(
            [],
            $this->client->createdGroups,
        );
        self::assertSame(
            [],
            $this->client->updatedGroups,
        );
        self::assertCount(
            1,
            $this->client->patches,
        );
    }

    public function testItDeletesDerivedGroupsOfAbrogatedBodies(): void
    {
        $bodies = self::getContainer()->get(BodyRepository::class)->findAbrogated();
        self::assertNotEmpty(
            $bodies,
            'The seed must contain an abrogated body.',
        );
        $group = new Group(
            displayName: 'BODY_ABROGATED',
        );
        $group->sourceKey = $bodies[0]->foundation->getHash();
        $group->scimId = 'group-remote-abrogated';
        $this->entityManager->persist($group);
        $this->entityManager->flush();
        $groupId = $group->id;

        $this->invoke(['--type' => ['group']]);

        self::assertContains(
            'group-remote-abrogated',
            $this->client->deletedGroups,
        );
        self::assertNull(
            self::getContainer()->get(GroupRepository::class)->find($groupId),
        );
    }

    public function testItSyncsTheCustomGroupsToo(): void
    {
        $body = self::getContainer()->get(BodyRepository::class)->findAll()[0];
        self::assertInstanceOf(
            Body::class,
            $body,
        );
        $group = $this->aCustomGroup($body);

        $this->invoke();

        $externalIds = [];
        foreach ($this->client->createdGroups as $created) {
            $externalIds[] = $created->externalId;
        }

        self::assertContains(
            (string) $group->sourceKey,
            $externalIds,
        );
    }

    public function testItDeletesTheAccountsOfGoneMembers(): void
    {
        $this->client->listedUsers = [
            new ScimUser(
                userName: 'm99999',
                externalId: '99999',
                remoteId: 'gone-1',
                active: true,
            ),
            new ScimUser(
                userName: 'm8000',
                externalId: '8000',
                remoteId: 'held-1',
                active: true,
            ),
        ];

        $this->invoke();

        self::assertSame(
            [
                'gone-1',
            ],
            $this->client->deletedUsers,
        );
        self::assertStringContainsString(
            'Deleted 1 account',
            $this->display,
        );
    }

    public function testItDeletesInactiveSyncAccountsAndLeavesNativeAccountsAlone(): void
    {
        $this->client->listedUsers = [
            new ScimUser(
                userName: 'm99998',
                remoteId: 'inactive-1',
                active: false,
            ),
            new ScimUser(
                userName: 'akadmin',
                remoteId: 'native-1',
            ),
        ];

        $this->invoke();

        self::assertSame(
            [
                'inactive-1',
            ],
            $this->client->deletedUsers,
        );
        self::assertStringContainsString(
            'm99998',
            $this->display,
        );
        self::assertStringNotContainsString(
            'akadmin',
            $this->display,
        );
    }

    public function testItReportsTheGroupsNoLocalGroupProduces(): void
    {
        $this->client->listedGroups = [
            new ScimGroup(
                displayName: 'Leftover body',
                externalId: 'BODY:BV-99999.99999.99999.99999',
                remoteId: 'group-remote-leftover',
            ),
            new ScimGroup(
                displayName: 'BOARD_Current',
                externalId: 'BOARD:current',
                remoteId: 'group-remote-current',
            ),
        ];

        $this->invoke();

        self::assertStringContainsString(
            'BODY:BV-99999.99999.99999.99999',
            $this->display,
        );
        self::assertStringNotContainsString(
            'BOARD:current',
            $this->display,
        );
    }

    public function testADryRunSyncsAndDeletesNothing(): void
    {
        $this->client->listedUsers = [
            new ScimUser(
                userName: 'm99999',
                remoteId: 'gone-1',
                active: true,
            ),
        ];

        $this->invoke(['--dry-run' => true]);

        self::assertSame(
            [],
            $this->client->createdUsers,
        );
        self::assertSame(
            [],
            $this->client->updatedUsers,
        );
        self::assertSame(
            [],
            $this->client->deletedUsers,
        );
        self::assertSame(
            [],
            $this->client->createdGroups,
        );
        self::assertStringContainsString(
            'would sync',
            $this->display,
        );
        self::assertStringContainsString(
            'would delete',
            $this->display,
        );
    }

    public function testTheTypeOptionLimitsTheRun(): void
    {
        $this->invoke(['--type' => ['user']]);
        self::assertSame(
            [],
            $this->client->createdGroups,
        );

        $this->client->reset();
        $this->invoke(['--type' => ['group']]);
        self::assertNotSame(
            [],
            $this->client->createdGroups,
        );
    }

    public function testAnUnknownTypeIsRefused(): void
    {
        $tester = new CommandTester($this->command);
        $tester->execute(['--type' => ['user', 'banana']]);

        self::assertSame(
            Command::INVALID,
            $tester->getStatusCode(),
        );
        self::assertStringContainsString(
            '--type may only be "user" and "group"',
            $tester->getDisplay(),
        );
    }

    public function testItStandsDownWhileAnotherRunIsStillInFlight(): void
    {
        $inFlight = $this->lockFactory->createLock('app:scim:reconcile');
        self::assertTrue($inFlight->acquire());

        $this->invoke();

        self::assertSame(
            [],
            $this->client->createdUsers,
        );
        self::assertStringContainsString(
            'still in flight, standing down',
            $this->display,
        );
    }

    public function testADeletionFailureDoesNotStopTheRun(): void
    {
        $this->client->listedUsers = [
            new ScimUser(
                userName: 'm99999',
                remoteId: 'gone-1',
                active: true,
            ),
            new ScimUser(
                userName: 'm99998',
                remoteId: 'gone-2',
                active: true,
            ),
        ];
        $this->client->deleteUserFailure = new ScimException(
            'DELETE /Users/gone-1',
            500,
            true,
            'The source is down',
        );

        $logger = self::createMock(LoggerInterface::class);
        $logger->expects(self::exactly(2))->method('warning');
        $this->command = $this->makeCommand($logger);

        $this->invoke();

        self::assertSame(
            [],
            $this->client->deletedUsers,
        );
        self::assertStringNotContainsString(
            'Deleted',
            $this->display,
        );
    }

    public function testTheOrphanReportStripsNonPrintableCharacters(): void
    {
        $this->client->listedGroups = [
            new ScimGroup(
                displayName: 'Escaped orphan',
                externalId: "GROUP:evil\x07\x1b[31m",
                remoteId: 'group-remote-evil',
            ),
        ];

        $this->invoke();

        self::assertStringContainsString(
            'GROUP:evil??[31m',
            $this->display,
        );
        self::assertStringNotContainsString(
            "\x07",
            $this->display,
        );
        self::assertStringNotContainsString(
            "\x1b",
            $this->display,
        );
    }

    public function testADryRunStillReportsTheGroupOrphans(): void
    {
        $this->client->listedGroups = [
            new ScimGroup(
                displayName: 'Deleted custom group',
                externalId: 'GROUP:99999',
                remoteId: 'group-remote-gone',
            ),
        ];

        $this->invoke(['--dry-run' => true]);

        self::assertStringContainsString(
            'would sync',
            $this->display,
        );
        self::assertStringContainsString(
            'GROUP:99999',
            $this->display,
        );
    }

    private function seedRemoteFromLocal(): void
    {
        $mapper = self::getContainer()->get(UserScimMapper::class);
        $remoteUsers = [];
        foreach (self::getContainer()->get(MemberRepository::class)->findAll() as $member) {
            if (
                $member->deleted
                || null === $member->scimId
            ) {
                continue;
            }

            $desired = $mapper->map(UserScimSource::fromMember($member));
            $remoteUsers[] = new ScimUser(
                userName: $desired->userName,
                externalId: $desired->externalId,
                givenName: $desired->givenName,
                familyName: $desired->familyName,
                formattedName: $desired->formattedName,
                emails: $desired->emails,
                active: $desired->active,
                remoteId: $member->scimId,
            );
        }

        $remoteGroups = [];
        foreach (self::getContainer()->get(GroupRepository::class)->findAll() as $group) {
            if (
                null === $group->scimId
                || null === $group->sourceKey
            ) {
                continue;
            }

            $externalId = $group->derived
                ? $this->groupResolver->externalId((string) $group->sourceKey)
                : ScimGroupKey::customExternalId((int) $group->id);
            if (null === $externalId) {
                continue;
            }

            $remoteGroups[] = new ScimGroup(
                displayName: $group->displayName,
                externalId: $externalId,
                memberRemoteIds: is_array($group->scimMembers)
                    ? $group->scimMembers
                    : [],
                remoteId: $group->scimId,
            );
        }

        $this->client->listedUsers = $remoteUsers;
        $this->client->listedGroups = $remoteGroups;
    }

    /**
     * @param array<string, mixed> $input
     */
    private function invoke(array $input = []): void
    {
        $tester = new CommandTester($this->command);
        $tester->execute($input);
        $this->display = $tester->getDisplay();
        self::assertSame(
            0,
            $tester->getStatusCode(),
            $this->display,
        );
    }

    private function makeCommand(?LoggerInterface $logger = null): ReconcileCommand
    {
        $container = self::getContainer();
        $logger ??= $this->logger;
        $command = new ReconcileCommand(
            $this->client,
            $container->get(MemberRepository::class),
            $container->get(GroupRepository::class),
            $this->groupResolver,
            $container->get(ScimGroupOrphans::class),
            new ScimSyncCoordinator(
                $this->client,
                $container->get(UserScimMapper::class),
                $container->get(GroupScimMapper::class),
                $this->groupResolver,
                $container->get(ScimGroupCatalog::class),
                $container->get(ScimGroupMembership::class),
                $container->get(ScimMemberGroups::class),
                $container->get(GroupRepository::class),
                $container->get(MemberRepository::class),
                $this->entityManager,
                $container->get(ScimObjectLock::class),
                $logger,
            ),
            $logger,
        );
        $command->setRunLockFactory($this->lockFactory);

        return $command;
    }
}
