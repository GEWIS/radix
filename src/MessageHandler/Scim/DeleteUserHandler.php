<?php

declare(strict_types=1);

namespace App\MessageHandler\Scim;

use App\Message\Scim\DeleteUserMessage;
use App\Service\Scim\ScimSyncCoordinator;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Deletes an account after its member was removed from the register.
 */
#[AsMessageHandler]
class DeleteUserHandler
{
    public function __construct(
        private readonly ScimSyncCoordinator $coordinator,
    ) {
    }

    public function __invoke(DeleteUserMessage $message): void
    {
        $this->coordinator->deleteUser(
            $message->getLidnr(),
            $message->getRemoteId(),
        );
    }
}
