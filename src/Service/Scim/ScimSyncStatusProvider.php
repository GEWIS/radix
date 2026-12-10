<?php

declare(strict_types=1);

namespace App\Service\Scim;

use App\Repository\Association\MemberRepository;
use App\Repository\User\GroupRepository;
use App\ViewModel\Scim\ScimSyncGroupRow;
use App\ViewModel\Scim\ScimSyncStatus;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

use function max;

/**
 * Reads the state of the SCIM sync for the administration's sync page: the configuration that
 * governs it, the objects the source manages, and where the newest push stands. Read-only; the
 * page's actions dispatch messages, they do not run here.
 */
final readonly class ScimSyncStatusProvider
{
    public function __construct(
        private MemberRepository $memberRepository,
        private GroupRepository $groupRepository,
        private ScimGroupResolver $groupResolver,
        #[Autowire(env: 'SCIM_AUTHENTIK_BASE_URL')]
        private string $baseUrl,
        private bool $scimEnabled,
    ) {
    }

    public function status(): ScimSyncStatus
    {
        $memberSyncedAt = $this->memberRepository->maxScimSyncedAt();
        $groupSyncedAt = $this->groupRepository->maxScimSyncedAt();

        return new ScimSyncStatus(
            enabled: $this->scimEnabled,
            baseUrl: $this->baseUrl,
            memberCount: $this->memberRepository->countWithScimId(),
            groupCount: $this->groupRepository->countWithScimId(),
            neverSynced: $this->memberRepository->countPushedWithoutSync()
                + $this->groupRepository->countPushedWithoutSync(),
            lastSyncedAt: match (true) {
                null === $memberSyncedAt => $groupSyncedAt,
                null === $groupSyncedAt => $memberSyncedAt,
                default => max(
                    $memberSyncedAt,
                    $groupSyncedAt,
                ),
            },
        );
    }

    /**
     * Every group the sync produces, association-wide: the groups the sync page lists and the
     * overview paginates. A group the sync has not pushed yet has no row of its own; its name
     * comes from the resolver instead, so the list contains every group the sync produces.
     *
     * @return list<ScimSyncGroupRow>
     */
    public function associationWideGroups(): array
    {
        $rows = [];
        foreach ($this->groupRepository->findAll() as $group) {
            if (null === $group->sourceKey) {
                continue;
            }

            $rows[$group->sourceKey] = $group;
        }

        $groups = [];
        foreach ($this->groupResolver->associationWideSourceKeys() as $sourceKey) {
            $row = $rows[$sourceKey] ?? null;
            $displayName = $row?->displayName;
            if (null === $displayName) {
                $displayName = $sourceKey;
                $resolved = $this->groupResolver->resolve($sourceKey);
                if (null !== $resolved) {
                    $displayName = $resolved->displayName;
                }
            }

            $groups[] = new ScimSyncGroupRow(
                displayName: $displayName,
                scimId: $row?->scimId,
                scimSyncedAt: $row?->scimSyncedAt,
            );
        }

        return $groups;
    }
}
