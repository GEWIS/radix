<?php

declare(strict_types=1);

namespace App\MessageHandler\Scim;

use App\Message\Scim\SyncAllMessage;
use App\Service\Scim\ScimSyncCoordinator;
use App\Service\Scim\ScimSyncLock;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Runs the sweep queued by the administration's full-sync button and releases the run lock
 * afterwards, whether the sweep succeeded or failed.
 */
#[AsMessageHandler]
final readonly class SyncAllHandler
{
    public function __construct(
        private ScimSyncCoordinator $coordinator,
        private ScimSyncLock $syncLock,
    ) {
    }

    public function __invoke(SyncAllMessage $message): void
    {
        try {
            $this->coordinator->sweep($message->isFullRepair());
        } finally {
            if (null !== $message->lockKey()) {
                $this->syncLock->release($message->lockKey());
            }
        }
    }
}
