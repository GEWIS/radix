<?php

declare(strict_types=1);

namespace App\MessageHandler\Scim;

use App\Message\Scim\SyncGroupMessage;
use App\Service\Scim\ScimSyncCoordinator;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Pushes one group through the coordinator, which creates any missing member accounts first
 * and resyncs the custom groups that contain a derived group whose membership changed.
 */
#[AsMessageHandler]
class SyncGroupHandler
{
    public function __construct(
        private readonly ScimSyncCoordinator $coordinator,
    ) {
    }

    public function __invoke(SyncGroupMessage $message): void
    {
        $this->coordinator->syncGroup($message->getSourceKey());
    }
}
