<?php

declare(strict_types=1);

namespace App\MessageHandler\Scim;

use App\Message\Scim\DeleteGroupMessage;
use App\Service\Scim\ScimSyncCoordinator;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Deletes a custom group's object from the SCIM source after its local row was removed.
 */
#[AsMessageHandler]
class DeleteGroupHandler
{
    public function __construct(
        private readonly ScimSyncCoordinator $coordinator,
    ) {
    }

    public function __invoke(DeleteGroupMessage $message): void
    {
        $this->coordinator->deleteRemoteGroup($message->getRemoteId());
    }
}
