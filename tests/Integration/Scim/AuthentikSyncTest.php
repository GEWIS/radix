<?php

declare(strict_types=1);

namespace App\Tests\Integration\Scim;

use App\Command\Scim\ClearCommand;
use App\Message\Scim\SyncGroupMessage;
use App\Message\Scim\SyncUserMessage;
use App\MessageHandler\Scim\SyncGroupHandler;
use App\MessageHandler\Scim\SyncUserHandler;
use App\Repository\Association\MemberRepository;
use App\Repository\User\GroupRepository;
use App\Service\Scim\GroupScimMapper;
use App\Service\Scim\ScimEmail;
use App\Service\Scim\ScimGroup;
use App\Service\Scim\ScimGroupResolver;
use App\Service\Scim\ScimSyncDispatcher;
use App\Service\Scim\ScimUser;
use App\Service\Scim\UserScimMapper;
use App\Tests\Support\BuildsScimAdministration;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\LoggerInterface;
use Symfony\Bridge\PhpUnit\Attribute\DnsSensitive;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

use function array_slice;
use function in_array;

/**
 * The sync handlers and the clear command against a real source: what the register holds reaches
 * the source as accounts and groups, a member the register stops holding as active leaves them,
 * and the clear takes away what the sync owns and nothing else.
 */
#[Group('authentik')]
#[DnsSensitive]
final class AuthentikSyncTest extends AuthentikIntegrationTestCase
{
    use BuildsScimAdministration;

    public function testTheHandlersPushTheAccountAndDeactivateItWhenTheMemberGoesInactive(): void
    {
        $member = self::getContainer()->get(MemberRepository::class)->findAll()[0];
        self::assertNotNull($member);

        $this->userHandler()->__invoke(new SyncUserMessage($member->lidnr));

        $pushed = $this->findUserByExternalId((string) $member->lidnr);
        self::assertNotNull($pushed);
        $this->rememberUser($pushed);
        self::assertSame(
            'm' . $member->lidnr,
            $pushed->userName,
        );
        self::assertTrue($pushed->active);

        $this->hideMember($member->lidnr);
        $this->userHandler()->__invoke(new SyncUserMessage($member->lidnr));

        $pushed = $this->findUserByExternalId((string) $member->lidnr);
        self::assertNotNull($pushed);
        self::assertFalse($pushed->active);
    }

    public function testACustomGroupPushesTheUnionOfItsMembers(): void
    {
        $members = array_slice(
            self::getContainer()->get(MemberRepository::class)->findAll(),
            0,
            2,
        );
        self::assertCount(
            2,
            $members,
        );

        $userHandler = $this->userHandler();
        foreach ($members as $member) {
            $userHandler->__invoke(new SyncUserMessage($member->lidnr));

            $user = $this->findUserByExternalId((string) $member->lidnr);
            self::assertNotNull($user);
            $this->rememberUser($user);
        }

        $child = $this->aCustomGroup(
            null,
            'SCIM live group',
        );
        $child->addMember($members[1]);
        $this->entityManager->flush();

        $parent = $this->aCustomGroup(
            null,
            'SCIM live group',
        );
        $parent->addMember($members[0]);
        $parent->addNestedGroup($child);
        $this->entityManager->flush();

        $this->groupHandler()->__invoke(new SyncGroupMessage(
            (string) $parent->sourceKey,
        ));

        $pushed = $this->findGroupByExternalId('GROUP:' . $parent->id);
        self::assertNotNull($pushed);
        $this->rememberGroup($pushed);
        self::assertEqualsCanonicalizing(
            [
                'm' . $members[0]->lidnr,
                'm' . $members[1]->lidnr,
            ],
            $this->userNamesOf($pushed->memberRemoteIds),
        );
    }

    public function testTheClearCommandRemovesWhatTheSyncOwnsAndNothingElse(): void
    {
        $member = self::getContainer()->get(MemberRepository::class)->findAll()[0];
        self::assertNotNull($member);
        $this->userHandler()->__invoke(new SyncUserMessage($member->lidnr));

        $pushedUser = $this->findUserByExternalId((string) $member->lidnr);
        self::assertNotNull($pushedUser);
        $this->rememberUser($pushedUser);

        $group = $this->aCustomGroup(
            null,
            'SCIM live group',
        );
        $group->addMember($member);
        $this->entityManager->flush();
        $this->groupHandler()->__invoke(new SyncGroupMessage(
            (string) $group->sourceKey,
        ));

        $pushedGroup = $this->findGroupByExternalId('GROUP:' . $group->id);
        self::assertNotNull($pushedGroup);
        // Remembered even though the clear command takes them away as its proof: the deletes are
        // idempotent, and a failed command must not leak them either.
        $this->rememberGroup($pushedGroup);

        $nativeUser = $this->client->createUser(
            new ScimUser(
                userName: 'native-probe',
                externalId: 'native-probe',
                givenName: 'Native',
                familyName: 'Probe',
                emails: [
                    new ScimEmail(
                        'native-probe@example.com',
                        true,
                        'work',
                    ),
                ],
            ),
        );
        $this->rememberUser($nativeUser);
        $nativeGroup = $this->client->createGroup(
            new ScimGroup(
                displayName: 'Native probe',
                externalId: 'native-probe-group',
            ),
        );
        $this->rememberGroup($nativeGroup);

        $command = new ClearCommand(
            $this->client,
            true,
            'test',
        );
        $command->run(
            new ArrayInput([]),
            new BufferedOutput(),
        );

        self::assertNull($this->findUserByExternalId((string) $member->lidnr));
        self::assertNull($this->findGroupByExternalId('GROUP:' . $group->id));
        self::assertNotNull($this->findUserByExternalId('native-probe'));
        self::assertNotNull($this->findGroupByExternalId('native-probe-group'));
    }

    /**
     * @param list<string> $remoteIds
     *
     * @return list<string>
     */
    private function userNamesOf(
        array $remoteIds,
    ): array {
        $names = [];
        foreach ($this->client->listUsers() as $user) {
            if (
                null === $user->remoteId
                || !in_array(
                    (string) $user->remoteId,
                    $remoteIds,
                    true,
                )
            ) {
                continue;
            }

            $names[] = (string) $user->userName;
        }

        return $names;
    }

    private function userHandler(): SyncUserHandler
    {
        $container = self::getContainer();

        return new SyncUserHandler(
            $this->client,
            $container->get(UserScimMapper::class),
            $container->get(MemberRepository::class),
            $container->get(ScimSyncDispatcher::class),
            $this->entityManager,
            $this->bus(),
            self::createStub(LoggerInterface::class),
            true,
        );
    }

    private function groupHandler(): SyncGroupHandler
    {
        $container = self::getContainer();

        return new SyncGroupHandler(
            $this->client,
            $container->get(GroupScimMapper::class),
            $container->get(ScimGroupResolver::class),
            $container->get(GroupRepository::class),
            $container->get(MemberRepository::class),
            $this->entityManager,
            $this->bus(),
            self::createStub(LoggerInterface::class),
            true,
        );
    }

    private function bus(): MessageBusInterface
    {
        $bus = self::createStub(MessageBusInterface::class);
        $bus->method('dispatch')
            ->willReturnCallback(
                static fn (object $message): Envelope => new Envelope($message),
            );

        return $bus;
    }
}
