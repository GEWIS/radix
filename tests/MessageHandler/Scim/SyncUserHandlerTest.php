<?php

declare(strict_types=1);

namespace App\Tests\MessageHandler\Scim;

use App\Entity\Association\Body;
use App\Entity\Association\Member;
use App\Entity\Register\Enums\MembershipTypes;
use App\Entity\Register\Enums\Studies;
use App\Entity\User\Group;
use App\Exception\Scim\ScimException;
use App\Exception\Scim\ScimNotFoundException;
use App\Message\Scim\SyncUserMessage;
use App\MessageHandler\Scim\SyncUserHandler;
use App\Repository\Association\BodyRepository;
use App\Repository\Association\MemberRepository;
use App\Repository\User\GroupRepository;
use App\Service\Scim\GroupScimMapper;
use App\Service\Scim\ScimGroup;
use App\Service\Scim\ScimGroupCatalog;
use App\Service\Scim\ScimGroupMembership;
use App\Service\Scim\ScimGroupResolver;
use App\Service\Scim\ScimMemberGroups;
use App\Service\Scim\ScimObjectLock;
use App\Service\Scim\ScimSyncCoordinator;
use App\Service\Scim\UserScimMapper;
use App\Tests\Integration\DatabaseTestCase;
use App\Tests\Support\BuildsScimAdministration;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\CoversClass;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

use function array_map;

#[CoversClass(SyncUserHandler::class)]
final class SyncUserHandlerTest extends DatabaseTestCase
{
    use BuildsScimAdministration;

    private const int MEMBER = 8000;

    private FakeScimClient $client;
    private MessageBusInterface $bus;

    /** @var list<object> */
    private array $dispatched = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->client = new FakeScimClient();
        $this->dispatched = [];
        $this->bus = self::createStub(MessageBusInterface::class);
        $this->bus->method('dispatch')
            ->willReturnCallback(function (object $message, array $context = []): Envelope {
                $this->dispatched[] = $message;

                return new Envelope($message);
            });
    }

    public function testItCreatesTheRemoteUserAndStoresTheScimId(): void
    {
        $this->handler()->__invoke(new SyncUserMessage(self::MEMBER));

        self::assertContains(
            'createUser',
            $this->client->calls,
        );
        self::assertNotEmpty($this->client->createdUsers);
        $sent = $this->client->createdUsers[0];
        self::assertSame(
            'm8000',
            $sent->userName,
        );
        self::assertSame(
            '8000',
            $sent->externalId,
        );
        self::assertTrue($sent->active);

        $member = $this->member();
        self::assertSame(
            'user-remote-1',
            $member->scimId,
        );
        self::assertNotNull($member->scimSyncedAt);
    }

    public function testItUpdatesWhenTheMemberCarriesAnId(): void
    {
        $member = $this->member();
        $member->scimId = 'user-remote-old';
        $this->entityManager->flush();

        $this->handler()->__invoke(new SyncUserMessage(self::MEMBER));

        self::assertContains(
            'updateUser',
            $this->client->calls,
        );
        self::assertSame(
            'user-remote-old',
            $this->member()->scimId,
        );
        self::assertNotNull($this->member()->scimSyncedAt);
    }

    public function testItSkipsAnUnchangedUser(): void
    {
        $handler = $this->handler();
        $handler->__invoke(new SyncUserMessage(self::MEMBER));
        $this->client->calls = [];

        $handler->__invoke(new SyncUserMessage(self::MEMBER));

        self::assertSame(
            [],
            $this->client->calls,
        );
    }

    public function testItRecreatesWhenTheRemoteObjectVanished(): void
    {
        $member = $this->member();
        $member->scimId = 'user-remote-old';
        $this->entityManager->flush();
        $this->client->updateUserFailure = new ScimNotFoundException('PUT /Users/user-remote-old');

        $this->handler()->__invoke(new SyncUserMessage(self::MEMBER));

        self::assertContains(
            'updateUser',
            $this->client->calls,
        );
        self::assertContains(
            'createUser',
            $this->client->calls,
        );
        self::assertSame(
            'user-remote-1',
            $this->member()->scimId,
        );
    }

    public function testItRethrowsAndKeepsTheIdOnAFailure(): void
    {
        $member = $this->member();
        $member->scimId = 'user-remote-old';
        $this->entityManager->flush();
        $this->client->updateUserFailure = new ScimException(
            'PUT /Users/user-remote-old',
            401,
            false,
            'Invalid token',
        );

        $caught = null;
        try {
            $this->handler()->__invoke(new SyncUserMessage(self::MEMBER));
        } catch (ScimException $exception) {
            $caught = $exception;
        }

        self::assertNotNull($caught);
        self::assertSame(
            'user-remote-old',
            $this->member()->scimId,
        );
        self::assertNull($this->member()->scimSyncedAt);
    }

    public function testItSyncsTheGroupsTheMemberBelongsToAfterANewId(): void
    {
        $this->handler()->__invoke(new SyncUserMessage(self::MEMBER));

        self::assertNotSame(
            [],
            $this->client->createdGroups,
        );
    }

    public function testItResyncsTheCustomGroupsOfTheMember(): void
    {
        $group = $this->aCustomGroupWithMember(self::MEMBER);

        $this->handler()->__invoke(new SyncUserMessage(self::MEMBER));

        $pushedNames = array_map(
            static fn (object $group): string => $group instanceof ScimGroup
                ? $group->displayName
                : '',
            $this->client->createdGroups,
        );
        self::assertContains(
            $group->displayName,
            $pushedNames,
        );
    }

    public function testItResyncsGroupsOfAnExpiredMember(): void
    {
        // An ordinary member update after expiry changes the account's active flag but not its
        // scimId; the groups must still be resynced or the expiry sweep skips the member because
        // scimSyncedAt is now newer than the expiration.
        $member = $this->member();
        $member->expiration = new DateTimeImmutable('-1 day');
        $member->scimId = 'user-remote-old';
        $this->entityManager->flush();

        $this->handler()->__invoke(new SyncUserMessage(self::MEMBER));

        self::assertContains(
            'updateUser',
            $this->client->calls,
        );
        self::assertNotSame(
            [],
            $this->client->createdGroups,
            'The expired member must be removed from the derived groups.',
        );
    }

    public function testItDoesNotResyncGroupsWhenThePushLeftTheIdAsItWas(): void
    {
        // The group resync runs only when the push established or changed the member's SCIM id:
        // an unchanged push resyncs nothing, so the nightly sweep pushes every group once
        // instead of once per member.
        $member = $this->member();
        $member->scimId = 'user-remote-old';
        $this->entityManager->flush();

        $this->handler()->__invoke(new SyncUserMessage(self::MEMBER));

        self::assertSame(
            [
                'updateUser',
            ],
            $this->client->calls,
        );
        self::assertSame(
            [],
            $this->dispatched,
        );
    }

    public function testItSyncsAMemberWithoutAWebsiteAccount(): void
    {
        $this->createMemberWithoutAccount(999_999);

        $this->handler()->__invoke(new SyncUserMessage(999_999));

        self::assertContains(
            'createUser',
            $this->client->calls,
        );
        self::assertSame(
            'm999999',
            $this->client->createdUsers[0]->userName,
        );
    }

    public function testItMarksALapsedMemberInactive(): void
    {
        $member = $this->createMemberWithoutAccount(999_997);
        $member->expiration = new DateTimeImmutable('-1 day');
        $this->entityManager->flush();

        $this->handler()->__invoke(new SyncUserMessage(999_997));

        self::assertContains(
            'createUser',
            $this->client->calls,
        );
        self::assertFalse($this->client->createdUsers[0]->active);
    }

    public function testItMarksALapsedGraduateInactive(): void
    {
        $member = $this->createMemberWithoutAccount(999_996);
        $member->type = MembershipTypes::Graduate;
        $member->expiration = new DateTimeImmutable('-1 day');
        $this->entityManager->flush();

        $this->handler()->__invoke(new SyncUserMessage(999_996));

        self::assertContains(
            'createUser',
            $this->client->calls,
        );
        self::assertFalse($this->client->createdUsers[0]->active);
    }

    public function testItDeletesTheRemoteAccountAndClearsTheIdentifiersOfADeletedMember(): void
    {
        $member = $this->member();
        $member->deleted = true;
        $member->scimId = 'user-remote-old';
        $member->scimHash = 'old-hash';
        $member->scimSyncedAt = new DateTimeImmutable('-1 day');
        $this->entityManager->flush();

        $this->handler()->__invoke(new SyncUserMessage(self::MEMBER, []));

        $member = $this->member();
        self::assertSame(
            [
                'user-remote-old',
            ],
            $this->client->deletedUsers,
        );
        self::assertNotContains(
            'updateUser',
            $this->client->calls,
        );
        self::assertNull($member->scimId);
        self::assertNull($member->scimHash);
        self::assertNull($member->scimSyncedAt);
    }

    public function testItDoesNotCreateAnAccountForADeletedMemberWithoutARemoteId(): void
    {
        $member = $this->createMemberWithoutAccount(999_995);
        $member->deleted = true;
        $this->entityManager->flush();

        $this->handler()->__invoke(new SyncUserMessage(999_995, []));

        self::assertSame(
            [],
            $this->client->calls,
        );
        self::assertNull($member->scimId);
    }

    public function testItDoesNothingForAMemberTheRegisterNoLongerHolds(): void
    {
        // The deletion of a gone member is the reconciliation's job, from the source's own
        // listing: a hard-deleted member leaves no projection row to store anything on.
        $this->handler()->__invoke(new SyncUserMessage(999_998));

        self::assertSame(
            [],
            $this->client->calls,
        );
        self::assertSame(
            [],
            $this->dispatched,
        );
    }

    private function handler(): SyncUserHandler
    {
        $container = self::getContainer();

        return new SyncUserHandler(
            new ScimSyncCoordinator(
                $this->client,
                $container->get(UserScimMapper::class),
                $container->get(GroupScimMapper::class),
                $container->get(ScimGroupResolver::class),
                $container->get(ScimGroupCatalog::class),
                $container->get(ScimGroupMembership::class),
                $container->get(ScimMemberGroups::class),
                $container->get(GroupRepository::class),
                $container->get(MemberRepository::class),
                $this->entityManager,
                $container->get(ScimObjectLock::class),
                self::createStub(LoggerInterface::class),
            ),
        );
    }

    private function member(): Member
    {
        $member = self::getContainer()->get(MemberRepository::class)->find(self::MEMBER);
        self::assertNotNull($member);

        return $member;
    }

    private function aCustomGroupWithMember(int $lidnr): Group
    {
        $body = self::getContainer()->get(BodyRepository::class)->findAll()[0];
        self::assertInstanceOf(
            Body::class,
            $body,
        );
        $member = self::getContainer()->get(MemberRepository::class)->find($lidnr);
        self::assertNotNull($member);

        $group = $this->aCustomGroup($body);
        $group->addMember($member);
        $this->entityManager->flush();

        return $group;
    }

    private function createMemberWithoutAccount(int $lidnr): Member
    {
        $member = new Member();
        $member->lidnr = $lidnr;
        $member->firstName = 'No';
        $member->middleName = '';
        $member->initials = 'N';
        $member->lastName = 'Account';
        $member->generation = 2024;
        $member->type = MembershipTypes::Ordinary;
        $member->study = Studies::Unknown;
        $member->changedOn = new DateTimeImmutable();
        $member->expiration = new DateTimeImmutable('+1 year');
        $member->birth = new DateTimeImmutable('2000-01-01');
        $this->entityManager->persist($member);
        $this->entityManager->flush();

        return $member;
    }
}
