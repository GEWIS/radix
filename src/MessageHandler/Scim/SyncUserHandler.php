<?php

declare(strict_types=1);

namespace App\MessageHandler\Scim;

use App\Message\Scim\SyncUserMessage;
use App\Service\Scim\ScimSyncCoordinator;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Pushes one member's account through the coordinator, which also owns the dependency on the
 * groups the member belongs to.
 */
#[AsMessageHandler]
class SyncUserHandler
{
    public function __construct(
        private readonly ScimSyncCoordinator $coordinator,
    ) {
    }

    public function __invoke(SyncUserMessage $message): void
    {
        $this->coordinator->syncUser(
            $message->getLidnr(),
            $message->getResyncGroupKeys(),
        );
    }
}
