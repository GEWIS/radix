<?php

declare(strict_types=1);

namespace App\Tests\MessageHandler\Scim;

use App\DataFixtures\Member\MemberPopulationFixture;
use App\Entity\Association\Body;
use App\Entity\User\Group;
use App\Exception\Scim\ScimException;
use App\Exception\Scim\ScimNotFoundException;
use App\Message\Scim\SyncGroupMessage;
use App\Message\Scim\SyncUserMessage;
use App\MessageHandler\Scim\SyncGroupHandler;
use App\Repository\Association\BodyMemberRepository;
use App\Repository\Association\MemberRepository;
use App\Repository\User\GroupRepository;
use App\Service\Scim\GroupScimMapper;
use App\Service\Scim\ScimGroupResolver;
use App\Tests\Integration\DatabaseTestCase;
use App\Tests\Support\BuildsScimAdministration;
use PHPUnit\Framework\Attributes\CoversClass;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

use function array_diff;
use function array_map;
use function array_slice;
use function array_values;
use function count;

#[CoversClass(SyncGroupHandler::class)]
final class SyncGroupHandlerTest extends DatabaseTestCase
{
    use BuildsScimAdministration;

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

        // Resolves the body the tests push, or skips: the seed must have one with current
        // members.
        $this->body();
    }

    public function testItCreatesTheActiveBodyGroupWithTheCurrentMembers(): void
    {
        $this->seedScimIds(
            $this->bodyLidnrs(),
        );

        $this->handler()->__invoke($this->bodyMessage());

        self::assertSame(
            [
                'createGroup',
            ],
            $this->client->calls,
        );
        self::assertCount(
            1,
            $this->client->createdGroups,
        );
        $group = $this->client->createdGroups[0];
        $body = $this->body();
        self::assertSame(
            'BODY_' . $body->abbr,
            $group->displayName,
        );
        // The external identifier is the foundation hash, not the abbreviation, so a later body
        // reusing the letters stays distinct.
        self::assertSame(
            'BODY:' . $body->foundation->getHash(),
            $group->externalId,
        );
        self::assertEqualsCanonicalizing(
            array_map(
                static fn (int $lidnr): string => 'user-remote-' . $lidnr,
                $this->bodyLidnrs(),
            ),
            $group->memberRemoteIds,
        );

        $row = $this->row();
        self::assertNotNull($row);
        self::assertTrue($row->derived);
        self::assertSame(
            $this->bodyHash(),
            $row->sourceKey,
        );
        self::assertSame(
            'group-remote-1',
            $row->scimId,
        );
        self::assertNotNull($row->scimSyncedAt);
    }

    public function testItDispatchesUserSyncsAndDefersWhenAMemberHasNoScimId(): void
    {
        $lidnrs = $this->bodyLidnrs();
        $this->seedScimIds([array_values($lidnrs)[0]]);

        $this->handler()->__invoke($this->bodyMessage());

        self::assertSame(
            [],
            $this->client->calls,
        );

        $expected = array_map(
            static fn (int $lidnr): SyncUserMessage => new SyncUserMessage($lidnr),
            array_values(array_diff($lidnrs, [array_values($lidnrs)[0]])),
        );
        self::assertEquals(
            $expected,
            $this->dispatched,
        );

        // The row is created on the first push even when the membership defers: it carries the
        // sync state the group will need once the members have their ids.
        $row = $this->row();
        self::assertNotNull($row);
        self::assertNull($row->scimId);
        self::assertNull($row->scimSyncedAt);
    }

    public function testItPushesTheFullStateOnEveryDispatch(): void
    {
        $this->seedScimIds(
            $this->bodyLidnrs(),
        );

        $handler = $this->handler();
        $handler->__invoke($this->bodyMessage());
        $this->client->calls = [];

        // Nothing is skipped: the push is idempotent and the source may have changed what it
        // holds, so the second dispatch updates the full state again.
        $handler->__invoke($this->bodyMessage());

        self::assertSame(
            [
                'updateGroup',
            ],
            $this->client->calls,
        );
        self::assertSame(
            'group-remote-1',
            $this->row()?->scimId,
        );
    }

    public function testItRecreatesWhenTheRemoteGroupVanished(): void
    {
        $this->seedScimIds(
            $this->bodyLidnrs(),
        );

        $handler = $this->handler();
        $handler->__invoke($this->bodyMessage());

        $this->client->updateGroupFailure = new ScimNotFoundException('PUT /Groups/group-remote-1');
        $this->client->calls = [];

        // The fake hands out a distinct id on every create, so the row's id below can only be
        // the recreated one.
        $handler->__invoke($this->bodyMessage());

        self::assertSame(
            [
                'updateGroup',
                'createGroup',
            ],
            $this->client->calls,
        );
        self::assertSame(
            'group-remote-2',
            $this->row()?->scimId,
        );
    }

    public function testItPushesTheUnionOfTheContainedGroupsAndLeavesInactiveMembersOut(): void
    {
        $lidnrs = array_slice(
            $this->bodyLidnrs(),
            0,
            2,
        );
        self::assertCount(
            2,
            $lidnrs,
            'The seed body must have at least two current members.',
        );
        $this->seedScimIds($lidnrs);
        // The seed hides these members at their own request; the union leaves them out, and the
        // source never hears of them.
        $child = $this->aCustomGroupWithMembers(
            [
                ...$lidnrs,
                MemberPopulationFixture::HIDDEN,
            ],
        );

        $parent = new Group(
            displayName: 'Union group',
            derived: false,
        );
        $parent->addNestedGroup($child);
        $this->entityManager->persist($parent);
        $this->entityManager->flush();
        $parent->sourceKey = 'GROUP:' . $parent->id;
        $this->entityManager->flush();

        $this->handler()->__invoke(new SyncGroupMessage(
            $parent->sourceKey,
        ));

        self::assertSame(
            [
                'createGroup',
            ],
            $this->client->calls,
        );
        $pushed = $this->client->createdGroups[0];
        self::assertSame(
            'Union group',
            $pushed->displayName,
        );
        self::assertSame(
            'GROUP:' . $parent->id,
            $pushed->externalId,
        );
        self::assertEqualsCanonicalizing(
            [
                'user-remote-' . $lidnrs[0],
                'user-remote-' . $lidnrs[1],
            ],
            $pushed->memberRemoteIds,
        );
    }

    public function testItPushesTheMembersOfADerivedGroupContainedInACustomGroup(): void
    {
        $lidnrs = $this->bodyLidnrs();
        $this->seedScimIds($lidnrs);

        // The derived row exists once the body group has been pushed.
        $this->handler()->__invoke($this->bodyMessage());
        $derived = $this->row();
        self::assertNotNull($derived);

        // The source contains users only, so a custom group that contains a derived group
        // contributes the derived group's register membership to its own.
        $parent = $this->aCustomGroup(
            $this->body(),
            'Union of body and study group',
        );
        $parent->addNestedGroup($derived);
        $this->entityManager->flush();

        $this->client->reset();

        $this->handler()->__invoke(new SyncGroupMessage(
            (string) $parent->sourceKey,
        ));

        $pushed = $this->client->createdGroups[0];
        self::assertSame(
            'Union of body and study group',
            $pushed->displayName,
        );
        self::assertEqualsCanonicalizing(
            array_map(
                static fn (int $lidnr): string => 'user-remote-' . $lidnr,
                $lidnrs,
            ),
            $pushed->memberRemoteIds,
        );
    }

    public function testAContainmentCycleDoesNotLoop(): void
    {
        $lidnrs = array_slice(
            $this->bodyLidnrs(),
            0,
            2,
        );
        $this->seedScimIds($lidnrs);

        // The two groups contain each other. The membership walk stops at the groups it has
        // already visited, so the cycle cannot loop; without that guard this test never ends.
        $first = $this->aCustomGroupWithMembers([$lidnrs[0]]);
        $second = $this->aCustomGroupWithMembers([$lidnrs[1]]);
        $first->addNestedGroup($second);
        $second->addNestedGroup($first);
        $this->entityManager->flush();

        $this->handler()->__invoke(new SyncGroupMessage(
            (string) $first->sourceKey,
        ));

        self::assertEqualsCanonicalizing(
            [
                'user-remote-' . $lidnrs[0],
                'user-remote-' . $lidnrs[1],
            ],
            $this->client->createdGroups[0]->memberRemoteIds,
        );
    }

    public function testItPushesTheCustomGroupWithItsStoredMembership(): void
    {
        $lidnrs = array_slice(
            $this->bodyLidnrs(),
            0,
            2,
        );
        $this->seedScimIds($lidnrs);
        $group = $this->aCustomGroupWithMembers($lidnrs);

        $this->handler()->__invoke(new SyncGroupMessage(
            (string) $group->sourceKey,
        ));

        self::assertSame(
            [
                'createGroup',
            ],
            $this->client->calls,
        );
        $pushed = $this->client->createdGroups[0];
        self::assertSame(
            'Study group',
            $pushed->displayName,
        );
        self::assertSame(
            'GROUP:' . $group->id,
            $pushed->externalId,
        );
        self::assertEqualsCanonicalizing(
            array_map(
                static fn (int $lidnr): string => 'user-remote-' . $lidnr,
                $lidnrs,
            ),
            $pushed->memberRemoteIds,
        );

        self::assertSame(
            'group-remote-1',
            $this->groupRepository()->find($group->id)?->scimId,
        );
    }

    public function testItDefersTheCustomGroupWhenAMemberHasNoScimId(): void
    {
        $lidnrs = $this->bodyLidnrs();
        $group = $this->aCustomGroupWithMembers(
            array_slice(
                $lidnrs,
                0,
                2,
            ),
        );

        $this->handler()->__invoke(new SyncGroupMessage(
            (string) $group->sourceKey,
        ));

        self::assertSame(
            [],
            $this->client->calls,
        );
        self::assertEquals(
            array_map(
                static fn (int $lidnr): SyncUserMessage => new SyncUserMessage($lidnr),
                array_slice(
                    $lidnrs,
                    0,
                    2,
                ),
            ),
            $this->dispatched,
        );
    }

    public function testItRethrowsAndKeepsTheStoredIdOnAFailure(): void
    {
        $this->seedScimIds(
            $this->bodyLidnrs(),
        );

        $handler = $this->handler();
        $handler->__invoke($this->bodyMessage());
        self::assertSame(
            'group-remote-1',
            $this->row()?->scimId,
        );

        // The error is recorded in the Messenger failed transport and the logs, not on the group:
        // a failed push leaves the SCIM id as it was.
        $this->client->updateGroupFailure = new ScimException(
            'PUT /Groups/group-remote-1',
            401,
            false,
            'Invalid token',
        );

        $caught = null;
        try {
            $handler->__invoke($this->bodyMessage());
        } catch (ScimException $exception) {
            $caught = $exception;
        }

        self::assertNotNull($caught);
        self::assertSame(
            'group-remote-1',
            $this->row()?->scimId,
        );
    }

    public function testItSkipsADerivedRowThatNoLongerResolves(): void
    {
        // A derived row whose source key the projection no longer resolves: the row stays, and
        // the reconciliation reports the remote object if the source still contains it.
        $group = new Group(
            displayName: 'BODY_GONE',
        );
        $group->sourceKey = 'BV-99999.99999.99999.99999';
        $this->entityManager->persist($group);
        $this->entityManager->flush();

        $this->handler()->__invoke(new SyncGroupMessage(
            'BV-99999.99999.99999.99999',
        ));

        self::assertSame(
            [],
            $this->client->calls,
        );
        self::assertSame(
            [],
            $this->dispatched,
        );
        $row = $this->groupRepository()->find($group->id);
        self::assertNotNull($row);
        self::assertNull($row->scimId);
    }

    public function testItStopsWhenTheSourceAnswersWithoutARemoteId(): void
    {
        $this->seedScimIds(
            $this->bodyLidnrs(),
        );
        $this->client->nextGroupId = null;

        $this->handler()->__invoke($this->bodyMessage());

        self::assertSame(
            [
                'createGroup',
            ],
            $this->client->calls,
        );
        $row = $this->row();
        self::assertNotNull($row);
        self::assertNull($row->scimId);
        self::assertNull($row->scimSyncedAt);
    }

    public function testItSkipsAKeyThatNamesNoGroup(): void
    {
        $handler = $this->handler();

        // A foundation hash the projection does not hold, and a custom group whose row is gone.
        $handler->__invoke(new SyncGroupMessage('BV-99999.99999.99999.99999'));
        $handler->__invoke(new SyncGroupMessage('GROUP:99999'));

        self::assertSame(
            [],
            $this->client->calls,
        );
        self::assertSame(
            [],
            $this->dispatched,
        );
        // Neither key gained a row; the assertion stays scoped to the two keys, so a group the
        // seed or another test stores cannot break it.
        self::assertNull(
            $this->groupRepository()->findOneBy(
                [
                    'sourceKey' => 'BV-99999.99999.99999.99999',
                ],
            ),
        );
        self::assertNull(
            $this->groupRepository()->findOneBy(
                [
                    'sourceKey' => 'GROUP:99999',
                ],
            ),
        );
    }

    public function testItDoesNothingWhenDisabled(): void
    {
        $this->handler(scimEnabled: false)->__invoke($this->bodyMessage());

        self::assertSame(
            [],
            $this->client->calls,
        );
        self::assertNull($this->row());
    }

    private function handler(bool $scimEnabled = true): SyncGroupHandler
    {
        $container = self::getContainer();

        return new SyncGroupHandler(
            $this->client,
            $container->get(GroupScimMapper::class),
            $container->get(ScimGroupResolver::class),
            $container->get(GroupRepository::class),
            $container->get(MemberRepository::class),
            $this->entityManager,
            $this->bus,
            self::createStub(LoggerInterface::class),
            $scimEnabled,
        );
    }

    /**
     * @param list<int> $lidnrs
     */
    private function seedScimIds(array $lidnrs): void
    {
        foreach ($lidnrs as $lidnr) {
            $member = self::getContainer()->get(MemberRepository::class)->find($lidnr);
            self::assertNotNull($member);
            $member->scimId = 'user-remote-' . $lidnr;
        }

        $this->entityManager->flush();
    }

    /**
     * @param list<int> $lidnrs
     */
    private function aCustomGroupWithMembers(array $lidnrs): Group
    {
        $group = $this->aCustomGroup(
            $this->body(),
        );
        foreach ($lidnrs as $lidnr) {
            $member = self::getContainer()->get(MemberRepository::class)->find($lidnr);
            self::assertNotNull($member);
            $group->addMember($member);
        }

        $this->entityManager->flush();

        return $group;
    }

    private function bodyHash(): string
    {
        return $this->body()->foundation->getHash();
    }

    /**
     * The seed body the tests push: the first body with enough current members for the
     * membership tests. The body's id is not pinned: the seed assigns it, and a reseed may
     * assign another.
     */
    private function body(): Body
    {
        foreach (
            $this->entityManager->getRepository(Body::class)->findBy(
                [],
                [
                    'id' => 'ASC',
                ],
            ) as $body
        ) {
            if (
                2 <= count(
                    $this->bodyMemberRepository()->findCurrentMemberLidnrs(
                        (int) $body->id,
                    ),
                )
            ) {
                return $body;
            }
        }

        self::markTestSkipped(
            'The seed must have a body with at least two current members.',
        );
    }

    /**
     * @return list<int>
     */
    private function bodyLidnrs(): array
    {
        return $this->bodyMemberRepository()->findCurrentMemberLidnrs(
            (int) $this->body()->id,
        );
    }

    private function bodyMessage(): SyncGroupMessage
    {
        return new SyncGroupMessage(
            $this->bodyHash(),
        );
    }

    private function bodyMemberRepository(): BodyMemberRepository
    {
        return self::getContainer()->get(BodyMemberRepository::class);
    }

    private function groupRepository(): GroupRepository
    {
        return self::getContainer()->get(GroupRepository::class);
    }

    private function row(): ?Group
    {
        return $this->groupRepository()->findOneBy(
            [
                'sourceKey' => $this->bodyHash(),
            ],
        );
    }
}
