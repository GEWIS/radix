<?php

declare(strict_types=1);

namespace App\Tests\Integration\Twig\Components\Notification;

use App\Entity\Application\Enums\NotificationType;
use App\Entity\Application\Notification;
use App\Entity\User\User;
use App\Tests\Integration\DatabaseTestCase;
use App\Twig\Components\Notification\Bell;
use DateTimeImmutable;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

use function array_column;
use function count;
use function implode;

/**
 * The notification centre now shows a mix of what went out to everyone and what was addressed to the member reading
 * it, so these exercise the real component over the real repository after authenticating on the token storage.
 *
 * Album #1 exists in the fixtures, which is what lets a broadcast notification resolve its subject.
 */
final class BellTest extends DatabaseTestCase
{
    public function testANotificationForEveryoneIsShownToEveryone(): void
    {
        $this->broadcast();
        $this->entityManager->flush();

        self::assertCount(
            1,
            $this->bellFor(8025)->getEntries(),
        );
    }

    public function testANotificationAddressedToTheMemberIsShownToThem(): void
    {
        $this->addressed(
            8025,
            'Gala',
        );
        $this->entityManager->flush();

        self::assertSame(
            ['Gala'],
            array_column(
                $this->bellFor(8025)->getEntries(),
                'name',
            ),
        );
    }

    public function testANotificationAddressedToSomeoneElseIsNotShown(): void
    {
        $this->addressed(
            8000,
            'Gala',
        );
        $this->entityManager->flush();

        self::assertSame(
            [],
            $this->bellFor(8025)->getEntries(),
        );
    }

    /**
     * A notification that has its own label is shown by that label rather than by its subject, which is what lets
     * notifications that outlive their subject stay readable.
     */
    public function testTheContextNameIsPreferredOverLookingTheSubjectUp(): void
    {
        $this->addressed(
            8025,
            'Gala',
        );
        $this->entityManager->flush();

        $entries = $this->bellFor(8025)->getEntries();

        self::assertCount(
            1,
            $entries,
        );
        self::assertSame(
            'Gala',
            $entries[0]['name'],
        );
    }

    /**
     * Ten lines each saying an account was signed in is a worse answer to "what happened" than one saying it was
     * signed in ten times.
     */
    public function testARunOfOneKindIsShownAsOneLine(): void
    {
        $this->signIn('Gala');
        $this->signIn('Gala');
        $this->signIn('Gala');
        $this->entityManager->flush();

        $entries = $this->bellFor(8025)->getEntries();

        self::assertCount(
            1,
            $entries,
        );
        self::assertCount(
            3,
            $entries[0]['ids'],
        );
    }

    /**
     * The badge counts notifications, not lines: a line representing three unread ones is three.
     */
    public function testTheBadgeCountsWhatIsBehindTheLines(): void
    {
        $this->signIn('Gala');
        $this->signIn('Borrel');
        $this->entityManager->flush();

        self::assertSame(
            2,
            $this->bellFor(8025)->getUnreadCount(),
        );
    }

    public function testActingOnALineCoversEverythingBehindIt(): void
    {
        $this->signIn('Gala');
        $this->signIn('Gala');
        $this->entityManager->flush();

        $bell = $this->bellFor(8025);
        $bell->markRead(implode(
            ',',
            $bell->getEntries()[0]['ids'],
        ));

        self::assertSame(
            0,
            $bell->getUnreadCount(),
        );
    }

    /**
     * No single one of them is what the reader is after, so a line representing several points at the list.
     */
    public function testALineStandingForSeveralPointsAtTheList(): void
    {
        $this->signIn('Gala');
        $this->signIn('Gala');
        $this->entityManager->flush();

        self::assertStringContainsString(
            'activities',
            $this->bellFor(8025)->getEntries()[0]['href'],
        );
    }

    /**
     * Two of the same kind far enough apart are two things that happened, not one thing that happened repeatedly.
     */
    public function testTheSameKindLongApartStaysApart(): void
    {
        $this->signIn('Gala');
        $this->signIn(
            'Gala',
            new DateTimeImmutable('-3 days'),
        );
        $this->entityManager->flush();

        self::assertCount(
            2,
            $this->bellFor(8025)->getEntries(),
        );
    }

    /**
     * Different kinds next to each other stay apart, however close together they arrived.
     */
    public function testDifferentKindsAreNotFoldedTogether(): void
    {
        $this->signIn('Gala');
        $this->broadcast();
        $this->entityManager->flush();

        self::assertCount(
            2,
            $this->bellFor(8025)->getEntries(),
        );
    }

    private function signIn(
        string $name,
        ?DateTimeImmutable $at = null,
    ): Notification {
        $notification = new Notification();
        $notification->type = NotificationType::SignupClosing;
        $notification->context = [
            'activityName' => $name,
            'activity' => '1',
        ];
        $notification->setRecipient(
            $this->member(8025),
            null,
        );
        $notification->createdAt = $at ?? new DateTimeImmutable();
        $this->entityManager->persist($notification);

        return $notification;
    }

    private function broadcast(): Notification
    {
        $notification = new Notification();
        $notification->type = NotificationType::AlbumPublished;
        $notification->subjectId = 1;
        $notification->createdAt = new DateTimeImmutable();
        $this->entityManager->persist($notification);

        return $notification;
    }

    private function addressed(
        int $userIdentifier,
        string $name,
    ): Notification {
        $notification = $this->signIn($name);
        $notification->setRecipient(
            $this->member($userIdentifier),
            null,
        );

        return $notification;
    }

    private function member(int $lidnr): User
    {
        $user = $this->entityManager->getRepository(User::class)->find($lidnr);
        self::assertInstanceOf(
            User::class,
            $user,
        );

        return $user;
    }

    /**
     * The register has no notification records of its own, so what it needs doing reaches the member who administers
     * it through their own bell. A member without the role is not shown any of it.
     */
    public function testTheRegistersOwnAreShownOnlyToWhoeverAdministersIt(): void
    {
        self::assertSame(
            [],
            $this->bellFor(8025)->getRegisterNotifications(),
            'A member who does not administer the register is told nothing about it.',
        );

        self::assertNotSame(
            [],
            $this->registerAdminBellFor(8025)->getRegisterNotifications(),
            'The seed is expected to leave the register with something to do.',
        );
    }

    /**
     * They have no read state, so marking everything read cannot clear them, and the badge still says so.
     */
    public function testTheRegistersOwnAreCountedByTheBadgeButNotByTheReadState(): void
    {
        $bell = $this->registerAdminBellFor(8025);
        $outstanding = count($bell->getRegisterNotifications());

        $bell->markAllRead();

        self::assertSame(
            0,
            $bell->getUnreadCount(),
        );
        self::assertSame(
            $outstanding,
            $bell->getBadgeCount(),
        );
    }

    /**
     * The same bell, read by a member who administers the register.
     */
    private function registerAdminBellFor(int $lidnr): Bell
    {
        self::getContainer()->get('security.token_storage')->setToken(new UsernamePasswordToken(
            $this->member($lidnr),
            'main',
            [
                'ROLE_USER',
                'ROLE_REGISTER_ADMIN',
            ],
        ));

        return self::getContainer()->get(Bell::class);
    }

    private function bellFor(int $lidnr): Bell
    {
        self::getContainer()->get('security.token_storage')->setToken(new UsernamePasswordToken(
            $this->member($lidnr),
            'main',
            ['ROLE_USER'],
        ));

        return self::getContainer()->get(Bell::class);
    }
}
