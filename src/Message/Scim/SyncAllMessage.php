<?php

declare(strict_types=1);

namespace App\Message\Scim;

use Symfony\Component\Lock\Key;

/**
 * One sweep of every account and group, queued as one message so an administrator's request
 * does not dispatch one message per object. A full repair ignores the content hashes.
 */
final readonly class SyncAllMessage
{
    public function __construct(
        private bool $fullRepair = false,
        private ?Key $lockKey = null,
    ) {
    }

    public function isFullRepair(): bool
    {
        return $this->fullRepair;
    }

    public function lockKey(): ?Key
    {
        return $this->lockKey;
    }
}
