<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service\Scim;

use App\Entity\Association\Member;
use App\Entity\User\Group;
use App\Repository\Association\MemberRepository;
use App\Repository\User\GroupRepository;
use App\Service\Scim\ScimGroupKey;
use App\Service\Scim\ScimGroupResolver;
use App\Service\Scim\ScimSyncStatusProvider;
use App\Tests\Integration\DatabaseTestCase;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\CoversClass;

use function array_map;
use function count;

/**
 * What the administration's sync page reads: total and synced object counts, the newest push,
 * the failed queue state and the association-wide groups listed read-only.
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

        self::assertNotSame(
            '',
            $status->baseUrl,
        );

        $memberRepository = self::getContainer()->get(MemberRepository::class);
        $groupRepository = self::getContainer()->get(GroupRepository::class);

        self::assertSame(
            $memberRepository->countAllMembers(),
            $status->memberTotal,
        );
        self::assertSame(
            $memberRepository->countSynced(),
            $status->memberSynced,
        );
        self::assertSame(
            $status->memberTotal - $status->memberSynced,
            $status->memberNotYetSynced,
        );
        self::assertSame(
            $groupRepository->countSynced(),
            $status->groupSynced,
        );
        self::assertSame(
            $status->groupTotal - $status->groupSynced,
            $status->groupNotYetSynced,
        );
        self::assertSame(
            $this->newestOf(
                $memberRepository->maxScimSyncedAt(),
                $groupRepository->maxScimSyncedAt(),
            )?->format('Y-m-d H:i:s'),
            $status->lastSyncedAt?->format('Y-m-d H:i:s'),
        );
        self::assertSame(
            0,
            $status->failedCount,
        );
        self::assertNull($status->lastError);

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
            $before->memberTotal,
            $status->memberTotal,
        );
        self::assertSame(
            $before->memberSynced + 1,
            $status->memberSynced,
        );
        self::assertSame(
            $before->memberNotYetSynced - 1,
            $status->memberNotYetSynced,
        );
        self::assertSame(
            $before->groupTotal + 1,
            $status->groupTotal,
        );
        self::assertSame(
            $before->groupSynced + 1,
            $status->groupSynced,
        );
        self::assertSame(
            $before->groupNotYetSynced,
            $status->groupNotYetSynced,
        );

        $newest = $this->newestOf(
            $before->lastSyncedAt,
            new DateTimeImmutable('2025-01-03 00:00:00'),
        );
        self::assertSame(
            $newest?->format('Y-m-d H:i:s'),
            $status->lastSyncedAt?->format('Y-m-d H:i:s'),
        );
    }

    public function testDeletedMembersAreExcludedFromTheCounts(): void
    {
        $before = $this->provider->status();

        $member = self::getContainer()->get(MemberRepository::class)->findAll()[0];
        self::assertInstanceOf(
            Member::class,
            $member,
        );
        $member->deleted = true;
        $member->scimId = 'remote-user';
        $member->scimSyncedAt = new DateTimeImmutable('2025-01-02 00:00:00');
        $this->entityManager->flush();

        $status = $this->provider->status();

        self::assertSame(
            $before->memberTotal - 1,
            $status->memberTotal,
        );
        self::assertSame(
            $before->memberSynced,
            $status->memberSynced,
        );
    }

    public function testAnIdWithoutATimestampIsNotCountedAsSynced(): void
    {
        $before = $this->provider->status();

        $member = self::getContainer()->get(MemberRepository::class)->findAll()[0];
        self::assertInstanceOf(
            Member::class,
            $member,
        );
        $member->scimId = 'remote-user';

        $this->aGroup(
            scimId: 'remote-group',
            syncedAt: null,
        );
        $this->entityManager->flush();

        $status = $this->provider->status();

        self::assertSame(
            $before->memberSynced,
            $status->memberSynced,
        );
        self::assertSame(
            $before->groupSynced,
            $status->groupSynced,
        );
        self::assertSame(
            $before->lastSyncedAt?->format('Y-m-d H:i:s'),
            $status->lastSyncedAt?->format('Y-m-d H:i:s'),
        );
    }

    public function testItListsTheAssociationWideGroupsWithTheirState(): void
    {
        $this->aGroup(
            sourceKey: ScimGroupKey::BOARD_CURRENT,
            displayName: 'BOARD_Current',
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
        ?string $scimId = null,
        ?DateTimeImmutable $syncedAt = null,
    ): Group {
        $group = new Group(
            displayName: $displayName,
        );
        if (null !== $sourceKey) {
            $group->sourceKey = $sourceKey;
        }

        $group->scimId = $scimId;
        $group->scimSyncedAt = $syncedAt;

        $this->entityManager->persist($group);

        return $group;
    }
}
