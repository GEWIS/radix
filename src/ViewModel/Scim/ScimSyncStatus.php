<?php

declare(strict_types=1);

namespace App\ViewModel\Scim;

use DateTimeImmutable;

/**
 * Everything the sync page shows about the SCIM sync: whether it is on, what the source is, how
 * many objects the source manages, and where the newest push stands. Read-only state; the page's
 * actions dispatch messages, they do not run here.
 *
 * Failures are not shown here: they are recorded in the Messenger failed transport and the logs,
 * and a stale {@see $lastSyncedAt} next to a failed transport entry is the per-object failure
 * signal.
 */
final readonly class ScimSyncStatus
{
    public function __construct(
        public bool $enabled,
        public string $baseUrl,
        public int $memberCount,
        public int $groupCount,
        public int $neverSynced,
        public ?DateTimeImmutable $lastSyncedAt,
    ) {
    }
}
