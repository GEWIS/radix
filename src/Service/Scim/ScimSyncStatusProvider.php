<?php

declare(strict_types=1);

namespace App\Service\Scim;

use App\Repository\Association\MemberRepository;
use App\Repository\User\GroupRepository;
use App\Service\Application\TransportStatusProvider;
use App\ViewModel\Scim\ScimSyncGroupRow;
use App\ViewModel\Scim\ScimSyncStatus;
use DateTimeImmutable;

use function array_filter;
use function array_unique;
use function array_values;
use function count;
use function max;
use function str_starts_with;

/**
 * Reads the state of the SCIM sync for the administration's sync page: the source, the local and
 * synced object counts, the newest push and the worker queue. Read-only; the page's actions
 * dispatch messages, they do not run here.
 */
final readonly class ScimSyncStatusProvider
{
    public function __construct(
        private MemberRepository $memberRepository,
        private GroupRepository $groupRepository,
        private ScimGroupResolver $groupResolver,
        private AuthentikEndpoint $endpoint,
        private TransportStatusProvider $transportStatusProvider,
        private ScimSyncLock $syncLock,
    ) {
    }

    public function status(): ScimSyncStatus
    {
        $memberSyncedAt = $this->memberRepository->maxScimSyncedAt();
        $groupSyncedAt = $this->groupRepository->maxScimSyncedAt();

        $memberTotal = $this->memberRepository->countAllMembers();
        $memberSynced = $this->memberRepository->countSynced();

        $groupTotal = $this->groupTotal();
        $groupSynced = $this->groupRepository->countSynced();

        $failed = $this->failedScimMessages();
        $queued = 0;
        foreach ($this->transportStatusProvider->transports() as $transport) {
            if ('scim' === $transport->name) {
                $queued = $transport->waiting ?? 0;
                break;
            }
        }

        return new ScimSyncStatus(
            baseUrl: $this->endpoint->scimBaseUrl(),
            memberTotal: $memberTotal,
            memberSynced: $memberSynced,
            memberNotYetSynced: max(
                0,
                $memberTotal - $memberSynced,
            ),
            groupTotal: $groupTotal,
            groupSynced: $groupSynced,
            groupNotYetSynced: max(
                0,
                $groupTotal - $groupSynced,
            ),
            lastSyncedAt: match (true) {
                null === $memberSyncedAt => $groupSyncedAt,
                null === $groupSyncedAt => $memberSyncedAt,
                default => max(
                    $memberSyncedAt,
                    $groupSyncedAt,
                ),
            },
            failedCount: $failed['count'],
            lastError: $failed['lastError'],
            lastFailedAt: $failed['lastFailedAt'],
            queued: $queued,
            fullSyncRunning: $this->syncLock->isRunning(),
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
                $displayName = $this->groupResolver->displayName($sourceKey) ?? $sourceKey;
            }

            $groups[] = new ScimSyncGroupRow(
                sourceKey: $sourceKey,
                displayName: $displayName,
                scimId: $row?->scimId,
                scimSyncedAt: $row?->scimSyncedAt,
            );
        }

        return $groups;
    }

    private function groupTotal(): int
    {
        $keys = $this->groupResolver->allSourceKeys();
        foreach ($this->groupRepository->findAll() as $group) {
            $keys[] = $group->sourceKey ?? 'group-row:' . $group->id;
        }

        return count(array_unique($keys));
    }

    /**
     * The failed SCIM messages currently in the failure transport, with the newest error.
     *
     * @return array{count: int, lastError: ?string, lastFailedAt: ?DateTimeImmutable}
     */
    private function failedScimMessages(): array
    {
        $failed = $this->transportStatusProvider->failed();

        $rows = array_values(array_filter(
            $failed->rows,
            static fn ($row): bool => str_starts_with(
                $row->class,
                'App\\Message\\Scim\\',
            ),
        ));

        $latest = $rows[0] ?? null;
        if (null === $latest) {
            return [
                'count' => 0,
                'lastError' => null,
                'lastFailedAt' => null,
            ];
        }

        return [
            'count' => count($rows),
            'lastError' => $latest->errorMessage,
            'lastFailedAt' => $latest->failedAt,
        ];
    }
}
