<?php

declare(strict_types=1);

namespace App\ViewModel\Scim;

use DateTimeImmutable;

/**
 * One association-wide derived group as the sync page shows it, read-only: the name the sync
 * pushes and the SCIM state of its row.
 */
final readonly class ScimSyncGroupRow
{
    public function __construct(
        public string $sourceKey,
        public string $displayName,
        public ?string $scimId,
        public ?DateTimeImmutable $scimSyncedAt,
    ) {
    }
}
