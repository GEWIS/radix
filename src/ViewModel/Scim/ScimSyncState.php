<?php

declare(strict_types=1);

namespace App\ViewModel\Scim;

use DateTimeImmutable;

/**
 * The state of one SCIM object as the administration shows it: synced when the last push wrote a
 * timestamp, pending before the source has ever returned an id, and failed when an id exists but
 * no push completed.
 */
enum ScimSyncState: string
{
    case Synced = 'synced';
    case Pending = 'pending';
    case Failed = 'failed';

    public static function for(
        ?string $scimId,
        ?DateTimeImmutable $scimSyncedAt,
    ): self {
        if (null !== $scimSyncedAt) {
            return self::Synced;
        }

        return null === $scimId
            ? self::Pending
            : self::Failed;
    }
}
