<?php

declare(strict_types=1);

namespace App\Tests\Integration\MessageHandler\Application;

use App\Entity\Application\Enums\NotificationType;
use App\Entity\Application\Notification;
use App\Entity\User\Enums\UserRoles;
use App\Message\Application\PublishDomainNotificationMessage;
use App\MessageHandler\Application\PublishDomainNotificationHandler;
use App\Tests\Integration\DatabaseTestCase;

/**
 * The handler drops anything whose subject it cannot name, since a subject can be gone by the time an announcement is
 * processed. A kind whose name is never resolved is therefore never announced at all, which is silent: nothing fails,
 * the notification does not appear.
 */
final class PublishDomainNotificationHandlerTest extends DatabaseTestCase
{
    public function testASubjectThatIsGoneIsNotAnnounced(): void
    {
        $this->handler()(new PublishDomainNotificationMessage(
            NotificationType::CompanyRevisionAwaitingReview,
            987654,
            UserRoles::CompanyAdmin,
        ));

        self::assertNull($this->entityManager->getRepository(Notification::class)->findOneBy([
            'type' => NotificationType::CompanyRevisionAwaitingReview,
            'subjectId' => 987654,
        ]));
    }

    private function handler(): PublishDomainNotificationHandler
    {
        return self::getContainer()->get(PublishDomainNotificationHandler::class);
    }
}
