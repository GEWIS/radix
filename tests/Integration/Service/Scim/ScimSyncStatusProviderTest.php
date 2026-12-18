<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service\Scim;

use App\Entity\Association\Member;
use App\Entity\User\Group;
use App\Repository\Association\MemberRepository;
use App\Repository\User\GroupRepository;
use App\Service\Scim\ScimGroupResolver;
use App\Service\Scim\ScimSyncStatusProvider;
use App\Tests\Integration\DatabaseTestCase;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\CoversClass;

use function array_map;
use function count;

/**
 * What the administration's sync page reads: the counts of the objects the source manages, the
 * newest push, the pushes that never completed, and the association-wide groups listed
 * read-only. The state is written by the sync handlers, so the tests build the state they report
 * and read the counts as a difference from the state before, so the seed's own contents stay out
 * of the assertions.
 */
#[CoversClass(ScimSyncStatusProvider::class)]
final class ScimSyncStatusProviderTest extends DatabaseTestCase
{
    private ScimSyncStatusProvider $provider;
    private ScimGroupResolver $groupResolver;

    protected function setUp(): void
    {
        parent::setUp();

        $this->provider = self::getContainer()->get(ScimSyncStatusProvider::class);
        $this->groupResolver = self::getContainer()->get(ScimGroupResolver::class);
    }

    public function testItReportsWhatTheRepositoriesHold(): void
    {
        $status = $this->provider->status();

        self::assertTrue($status->enabled);
        // The base URL is the environment's configuration, not behaviour; only that it is passed
        // through matters here.
        self::assertNotSame(
            '',
            $status->baseUrl,
        );

        $memberRepository = self::getContainer()->get(MemberRepository::class);
        $groupRepository = self::getContainer()->get(GroupRepository::class);

        self::assertSame(
            $memberRepository->countWithScimId(),
            $status->memberCount,
        );
        self::assertSame(
            $groupRepository->countWithScimId(),
            $status->groupCount,
        );
        self::assertSame(
            $memberRepository->countPushedWithoutSync()
                + $groupRepository->countPushedWithoutSync(),
            $status->neverSynced,
        );
        self::assertSame(
            $this->newestOf(
                $memberRepository->maxScimSyncedAt(),
                $groupRepository->maxScimSyncedAt(),
            )?->format('Y-m-d H:i:s'),
            $status->lastSyncedAt?->format('Y-m-d H:i:s'),
        );

        // Every association-wide group is still listed, without a SCIM state until it is pushed.
        $rows = $this->provider->associationWideGroups();
        self::assertCount(
            count($this->groupResolver->associationWideSourceKeys()),
            $rows,
        );
        self::assertContains(
            'BOARD_Current',
            array_map(
                static fn (object $group): string => $group->displayName,
                $rows,
            ),
        );
    }

    public function testItCountsTheObjectsAndReportsTheNewestPush(): void
    {
        $before = $this->provider->status();

        $member = self::getContainer()->get(MemberRepository::class)->findAll()[0];
        self::assertInstanceOf(
            Member::class,
            $member,
        );
        $member->scimId = 'remote-user';
        $member->scimSyncedAt = new DateTimeImmutable('2025-01-02 00:00:00');

        $this->aGroup(
            scimId: 'remote-group',
            syncedAt: new DateTimeImmutable('2025-01-03 00:00:00'),
        );

        $this->entityManager->flush();

        $status = $this->provider->status();

        self::assertSame(
            $before->memberCount + 1,
            $status->memberCount,
        );
        self::assertSame(
            $before->groupCount + 1,
            $status->groupCount,
        );
        // Both pushes completed, so nothing new is never-synced.
        self::assertSame(
            $before->neverSynced,
            $status->neverSynced,
        );
        // The newest of the two pushes, unless the state before held a newer one.
        $newest = $this->newestOf(
            $before->lastSyncedAt,
            new DateTimeImmutable('2025-01-03 00:00:00'),
        );
        self::assertSame(
            $newest?->format('Y-m-d H:i:s'),
            $status->lastSyncedAt?->format('Y-m-d H:i:s'),
        );
    }

    public function testItReportsTheObjectsWhosePushNeverCompleted(): void
    {
        $before = $this->provider->status();

        $member = self::getContainer()->get(MemberRepository::class)->findAll()[0];
        self::assertInstanceOf(
            Member::class,
            $member,
        );
        // A SCIM id without a sync timestamp: the sync sets both together on a successful
        // push, so the test writes the id alone to build this state.
        $member->scimId = 'remote-user';

        $this->aGroup(
            scimId: 'remote-group',
            syncedAt: null,
        );

        $this->entityManager->flush();

        $status = $this->provider->status();

        self::assertSame(
            $before->neverSynced + 2,
            $status->neverSynced,
        );
        // No completed push was added, so the newest push is the one from before.
        self::assertSame(
            $before->lastSyncedAt?->format('Y-m-d H:i:s'),
            $status->lastSyncedAt?->format('Y-m-d H:i:s'),
        );
    }

    public function testItListsTheAssociationWideGroupsWithTheirState(): void
    {
        $this->aGroup(
            sourceKey: ScimGroupResolver::BOARD_CURRENT,
            displayName: 'BOARD_Current',
            boardMarker: ScimGroupResolver::BOARD_CURRENT,
            scimId: 'remote-board',
            syncedAt: new DateTimeImmutable('2025-01-02 00:00:00'),
        );
        $this->entityManager->flush();

        $current = null;
        foreach ($this->provider->associationWideGroups() as $group) {
            if ('BOARD_Current' === $group->displayName) {
                $current = $group;

                break;
            }
        }

        self::assertNotNull($current);
        self::assertSame(
            'remote-board',
            $current->scimId,
        );
        self::assertSame(
            '2025-01-02 00:00:00',
            $current->scimSyncedAt?->format('Y-m-d H:i:s'),
        );
    }

    private function newestOf(
        ?DateTimeImmutable $a,
        ?DateTimeImmutable $b,
    ): ?DateTimeImmutable {
        return match (true) {
            null === $a => $b,
            null === $b => $a,
            default => $a > $b ? $a : $b,
        };
    }

    private function aGroup(
        ?string $sourceKey = null,
        string $displayName = 'Study group',
        ?string $boardMarker = null,
        ?string $scimId = null,
        ?DateTimeImmutable $syncedAt = null,
    ): Group {
        $group = new Group(
            displayName: $displayName,
        );
        if (null !== $sourceKey) {
            $group->sourceKey = $sourceKey;
        }

        if (null !== $boardMarker) {
            $group->boardMarker = $boardMarker;
        }

        $group->scimId = $scimId;
        $group->scimSyncedAt = $syncedAt;

        $this->entityManager->persist($group);

        return $group;
    }
}
