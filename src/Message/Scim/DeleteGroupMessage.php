<?php

declare(strict_types=1);

namespace App\Message\Scim;

/**
 * A deleted custom group's remote object must be deleted. The SCIM id is captured before the
 * local row is removed.
 */
final readonly class DeleteGroupMessage
{
    public function __construct(
        private string $remoteId,
    ) {
    }

    public function getRemoteId(): string
    {
        return $this->remoteId;
    }
}
