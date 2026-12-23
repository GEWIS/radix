<?php

declare(strict_types=1);

namespace App\Tests\Entity\Application\Enums;

use App\Entity\Application\Enums\NotificationCategory;
use App\Entity\Application\Enums\NotificationType;
use App\Security\User\Firewall;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * A notification's appearance lives in the enum: its icon, topic, summary line and link. A wrong entry only shows in
 * the notification centre, so every case is checked here.
 */
#[CoversClass(NotificationType::class)]
final class NotificationTypePresentationTest extends TestCase
{
    private const array PROPOSAL_STATES = [
        NotificationType::ActivityProposalScheduled,
        NotificationType::ActivityProposalDeclined,
        NotificationType::ActivityProposalBudgetDue,
        NotificationType::ActivityProposalLapsed,
    ];

    public function testEveryKindHasAnIconCategoryAndLinkLabel(): void
    {
        foreach (NotificationType::cases() as $type) {
            self::assertNotSame(
                '',
                $type->icon(),
                $type->value,
            );
            self::assertNotSame(
                '',
                $type->linkLabel()->getMessage(),
                $type->value,
            );
            self::assertNotSame(
                '',
                $type->route(),
                $type->value,
            );
            self::assertNotSame(
                '',
                $type->manyRoute(),
                $type->value,
            );
        }
    }

    /**
     * Icons are there to tell kinds apart at a glance; two unrelated things sharing one is the bug this catches.
     */
    public function testKindsThatAreDifferentThingsDoNotShareAnIcon(): void
    {
        self::assertSame(
            'fa-images',
            NotificationType::AlbumPublished->icon(),
        );
        self::assertSame(
            'fa-calendar-day',
            NotificationType::ActivityPublished->icon(),
        );
        self::assertNotSame(
            NotificationType::SignupClosing->icon(),
            NotificationType::ActivityProposalScheduled->icon(),
        );
    }

    public function testEveryKindGroupsItsSubjects(): void
    {
        foreach (NotificationType::cases() as $type) {
            self::assertTrue(
                $type->groupsAcrossSubjects(),
                $type->value,
            );
        }
    }

    public function testEveryKindBelongsToTheTopicTheSettingsPageGroupsItUnder(): void
    {
        self::assertSame(
            NotificationCategory::Albums,
            NotificationType::AlbumPublished->category(),
        );
        self::assertSame(
            NotificationCategory::Activities,
            NotificationType::ActivityPublished->category(),
        );
        self::assertSame(
            NotificationCategory::DataExports,
            NotificationType::DataExportReady->category(),
        );
        self::assertSame(
            NotificationCategory::ActivityReviews,
            NotificationType::ActivityAwaitingReview->category(),
        );
        self::assertSame(
            NotificationCategory::CareerReviews,
            NotificationType::CompanyRevisionAwaitingReview->category(),
        );
        self::assertSame(
            NotificationCategory::BodyReviews,
            NotificationType::BodyInformationRevisionAwaitingReview->category(),
        );
        self::assertSame(
            NotificationCategory::PollReviews,
            NotificationType::PollRevisionAwaitingReview->category(),
        );
        self::assertSame(
            NotificationCategory::SignupReminders,
            NotificationType::SignupClosing->category(),
        );
        self::assertSame(
            NotificationCategory::OptionCalendar,
            NotificationType::ActivityProposalLapsed->category(),
        );
    }

    /**
     * A summary line always has a count and the count is what makes it a summary.
     */
    public function testASummaryLineCarriesTheCount(): void
    {
        foreach (NotificationType::cases() as $type) {
            $message = $type->manyMessage(3);

            self::assertStringContainsString(
                '%count%',
                $message->getMessage(),
                $type->value,
            );
            self::assertSame(
                ['%count%' => 3],
                $message->getParameters(),
                $type->value,
            );
        }
    }

    /**
     * A kind about a page that needs no parameters says so, while one about a subject passes that subject through.
     */
    public function testRouteParametersOnlyPassWhatTheTargetPageNeeds(): void
    {
        self::assertSame(
            [
                'type' => 'album',
                'album' => 12,
            ],
            NotificationType::AlbumPublished->routeParameters(12),
        );
        self::assertSame(
            ['activity' => 12],
            NotificationType::ActivityPublished->routeParameters(12),
        );

        foreach (
            [
                NotificationType::ActivityAwaitingReview,
                NotificationType::CompanyRevisionAwaitingReview,
                NotificationType::VacancyRevisionAwaitingReview,
                NotificationType::BodyInformationRevisionAwaitingReview,
                NotificationType::PollRevisionAwaitingReview,
            ] as $type
        ) {
            self::assertSame(
                ['revision' => 12],
                $type->routeParameters(12),
                $type->value,
            );
        }

        foreach (
            [
                NotificationType::DataExportReady,
                NotificationType::ActivityProposalAwaitingDecision,
            ] as $type
        ) {
            self::assertSame(
                [],
                $type->routeParameters(12),
                $type->value,
            );
            self::assertSame(
                [],
                $type->routeParameters(null),
                $type->value,
            );
        }
    }

    /**
     * A reminder and a proposal concern something that recurs, so that thing lives in the notification's context
     * rather than in its subject, which has a unique index over the kind.
     */
    public function testRecurringKindsTakeTheirSubjectFromTheContext(): void
    {
        foreach (
            [
                NotificationType::SignupClosing,
                NotificationType::SignupClosingWithFields,
            ] as $type
        ) {
            self::assertSame(
                ['activity' => '9'],
                $type->routeParameters(
                    12,
                    ['activity' => '9'],
                ),
                $type->value,
            );
            self::assertSame(
                [],
                $type->routeParameters(12),
                $type->value,
            );
        }

        foreach (self::PROPOSAL_STATES as $type) {
            self::assertSame(
                ['proposal' => '9'],
                $type->routeParameters(
                    12,
                    ['proposal' => '9'],
                ),
                $type->value,
            );
            self::assertSame(
                [],
                $type->routeParameters(12),
                $type->value,
            );
        }
    }

    /**
     * A single notification points at one thing and a run of them at the list they belong to; an account notice points
     * at the member's security page.
     */
    public function testASingleNotificationAndARunPointAtDifferentPages(): void
    {
        self::assertSame(
            'photo/album',
            NotificationType::AlbumPublished->route(),
        );
        self::assertSame(
            'photo/index',
            NotificationType::AlbumPublished->manyRoute(),
        );
        self::assertSame(
            'activity/view',
            NotificationType::ActivityPublished->route(),
        );
        self::assertSame(
            'activity/index',
            NotificationType::ActivityPublished->manyRoute(),
        );

        foreach (NotificationType::cases() as $type) {
            self::assertNotSame(
                '',
                $type->route(Firewall::Main),
                $type->value,
            );
            self::assertNotSame(
                '',
                $type->manyRoute(Firewall::Main),
                $type->value,
            );
        }
    }
}
