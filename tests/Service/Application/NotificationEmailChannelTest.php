<?php

declare(strict_types=1);

namespace App\Tests\Service\Application;

use App\Entity\Application\Enums\NotificationType;
use App\Entity\Application\Notification;
use App\Entity\Association\Member;
use App\Entity\User\PendingNotificationEmail;
use App\Entity\User\User;
use App\Repository\User\NotificationEmailSubscriptionRepository;
use App\Service\Application\NotificationEmailChannel;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;

final class NotificationEmailChannelTest extends TestCase
{
    public function testASubscriberWithAnEmailIsQueued(): void
    {
        $subscriptions = self::createStub(NotificationEmailSubscriptionRepository::class);
        $subscriptions->method('findSubscribedUsers')->willReturn([$this->subscriber('ada@example.com')]);

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::once())
            ->method('persist')
            ->with(self::isInstanceOf(PendingNotificationEmail::class));
        $entityManager->expects(self::once())->method('flush');

        new NotificationEmailChannel($subscriptions, $entityManager)->deliver($this->notification());
    }

    public function testNothingIsQueuedWithoutSubscribers(): void
    {
        $subscriptions = self::createStub(NotificationEmailSubscriptionRepository::class);
        $subscriptions->method('findSubscribedUsers')->willReturn([]);

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::never())->method('persist');
        $entityManager->expects(self::never())->method('flush');

        new NotificationEmailChannel($subscriptions, $entityManager)->deliver($this->notification());
    }

    /**
     * A notification addressed to one user must not be delivered to anyone else. Were it to reach the subscriber
     * fan-out, it would be mailed to every member who opted into its category.
     */
    public function testANotificationAddressedToSomeoneIsNeverQueued(): void
    {
        $subscriptions = $this->createMock(NotificationEmailSubscriptionRepository::class);
        $subscriptions->expects(self::never())->method('findSubscribedUsers');

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::never())->method('persist');
        $entityManager->expects(self::never())->method('flush');

        $notification = $this->notification();
        $notification->setRecipient(
            self::createStub(User::class),
            null,
        );

        new NotificationEmailChannel($subscriptions, $entityManager)->deliver($notification);
    }

    private function subscriber(string $email): User
    {
        $member = self::createStub(Member::class);
        $member->email = $email;
        $member->deleted = false;
        $member->hidden = false;
        $member->method('isExpired')->willReturn(false);

        $user = self::createStub(User::class);
        $user->member = $member;

        return $user;
    }

    private function notification(): Notification
    {
        $notification = new Notification();
        $notification->type = NotificationType::AlbumPublished;
        $notification->subjectId = 1;

        return $notification;
    }
}
