<?php

declare(strict_types=1);

namespace App\Message\Scim;

/**
 * A member's account must be pushed to the SCIM source.
 *
 * The message contains the membership number and, when a member state change affected group
 * membership, the old and new group source keys to resync after the account is current. A
 * redelivery re-reads the fresh state and arrives at the same result.
 */
final readonly class SyncUserMessage
{
    /**
     * @param list<string>|null $resyncGroupKeys
     */
    public function __construct(
        private int $lidnr,
        private ?array $resyncGroupKeys = null,
    ) {
    }

    public function getLidnr(): int
    {
        return $this->lidnr;
    }

    /**
     * @return list<string>|null
     */
    public function getResyncGroupKeys(): ?array
    {
        return $this->resyncGroupKeys;
    }
}
