<?php

declare(strict_types=1);

namespace App\Message\Scim;

/**
 * A group's full state (name, identifier, membership) must be pushed to the SCIM source.
 *
 * The message carries the group's source key only: the handler loads the fresh state, so a
 * redelivery after a crash or a retry arrives at the same result as the original. A derived
 * group's key is a body's foundation hash, a board key or a status key; a custom group carries
 * its own `GROUP:<id>` key.
 */
final readonly class SyncGroupMessage
{
    public function __construct(
        private string $sourceKey,
    ) {
    }

    public function getSourceKey(): string
    {
        return $this->sourceKey;
    }
}
