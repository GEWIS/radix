<?php

declare(strict_types=1);

namespace App\Message\Scim;

/**
 * An account whose member was removed from the register must be deleted from the SCIM source.
 * The SCIM id is captured before the projection row is removed.
 */
final readonly class DeleteUserMessage
{
    public function __construct(
        private int $lidnr,
        private string $remoteId,
    ) {
    }

    public function getLidnr(): int
    {
        return $this->lidnr;
    }

    public function getRemoteId(): string
    {
        return $this->remoteId;
    }
}
