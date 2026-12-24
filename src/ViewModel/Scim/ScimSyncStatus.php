<?php

declare(strict_types=1);

namespace App\ViewModel\Scim;

use DateTimeImmutable;

/**
 * Everything the sync page shows about the SCIM sync: the source, how many objects exist locally
 * and have been synced, the newest push, and the state of the worker queue. Read-only state;
 * the page's actions dispatch messages, they do not run here.
 */
final readonly class ScimSyncStatus
{
    public function __construct(
        public string $baseUrl,
        public int $memberTotal,
        public int $memberSynced,
        public int $memberNotYetSynced,
        public int $groupTotal,
        public int $groupSynced,
        public int $groupNotYetSynced,
        public ?DateTimeImmutable $lastSyncedAt,
        public int $failedCount,
        public ?string $lastError,
        public ?DateTimeImmutable $lastFailedAt,
        public int $queued,
        public bool $fullSyncRunning,
    ) {
    }
}
