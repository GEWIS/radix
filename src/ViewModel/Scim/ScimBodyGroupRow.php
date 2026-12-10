<?php

declare(strict_types=1);

namespace App\ViewModel\Scim;

use DateTimeImmutable;

/**
 * One derived group of a body as its groups page shows it, read-only: the name and the member
 * count the resolver derived from the register, and the SCIM state of the row.
 */
final readonly class ScimBodyGroupRow
{
    public function __construct(
        public string $sourceKey,
        public string $displayName,
        public int $memberCount,
        public ?string $scimId,
        public ?DateTimeImmutable $scimSyncedAt,
    ) {
    }
}
