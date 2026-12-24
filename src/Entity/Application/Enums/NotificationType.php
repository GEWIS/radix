<?php

declare(strict_types=1);

namespace App\Entity\Application\Enums;

use App\Security\User\Firewall;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * The kind of event a persisted {@see \App\Entity\Application\Notification} records. Drives the icon
 * shown in the notification centre and, as a category, the per-member email opt-in. It also defines
 * everything a notification contains: the sentence, where it points and what the link reads, so a
 * notification row only has to record its subject.
 */
enum NotificationType: string
{
    case AlbumPublished = 'album_published';
    case ActivityPublished = 'activity_published';
    case DataExportReady = 'data_export_ready';
    case ActivityAwaitingReview = 'activity_awaiting_review';
    case SignupClosing = 'signup_closing';
    case SignupClosingWithFields = 'signup_closing_with_fields';
    case CompanyRevisionAwaitingReview = 'company_revision_awaiting_review';
    case VacancyRevisionAwaitingReview = 'vacancy_revision_awaiting_review';
    case BodyInformationRevisionAwaitingReview = 'body_information_revision_awaiting_review';
    case PollRevisionAwaitingReview = 'poll_revision_awaiting_review';
    case ActivityProposalAwaitingDecision = 'proposal_awaiting_decision';
    case ActivityProposalScheduled = 'activity_proposal_scheduled';
    case ActivityProposalDeclined = 'activity_proposal_declined';
    case ActivityProposalBudgetDue = 'activity_proposal_budget_due';
    case ActivityProposalLapsed = 'activity_proposal_lapsed';

    public function icon(): string
    {
        return match ($this) {
            self::AlbumPublished => 'fa-images',
            self::ActivityPublished => 'fa-calendar-day',
            self::DataExportReady => 'fa-file-arrow-down',
            self::ActivityAwaitingReview => 'fa-clipboard-check',
            self::SignupClosing, self::SignupClosingWithFields => 'fa-hourglass-half',
            self::CompanyRevisionAwaitingReview, self::VacancyRevisionAwaitingReview => 'fa-clipboard-check',
            self::BodyInformationRevisionAwaitingReview => 'fa-clipboard-check',
            self::PollRevisionAwaitingReview => 'fa-square-poll-vertical',
            self::ActivityProposalAwaitingDecision => 'fa-calendar-plus',
            self::ActivityProposalScheduled => 'fa-calendar-check',
            self::ActivityProposalDeclined => 'fa-calendar-xmark',
            self::ActivityProposalBudgetDue => 'fa-hourglass-half',
            self::ActivityProposalLapsed => 'fa-calendar-xmark',
        };
    }

    /**
     * The topic a member sees this under. Several kinds share one where they are one thing to the member reading them.
     */
    public function category(): NotificationCategory
    {
        return match ($this) {
            self::AlbumPublished => NotificationCategory::Albums,
            self::ActivityPublished => NotificationCategory::Activities,
            self::DataExportReady => NotificationCategory::DataExports,
            self::ActivityAwaitingReview => NotificationCategory::ActivityReviews,
            self::SignupClosing, self::SignupClosingWithFields => NotificationCategory::SignupReminders,
            self::CompanyRevisionAwaitingReview, self::VacancyRevisionAwaitingReview
                => NotificationCategory::CareerReviews,
            self::BodyInformationRevisionAwaitingReview => NotificationCategory::BodyReviews,
            self::PollRevisionAwaitingReview => NotificationCategory::PollReviews,
            self::ActivityProposalAwaitingDecision, self::ActivityProposalScheduled,
            self::ActivityProposalDeclined, self::ActivityProposalBudgetDue,
            self::ActivityProposalLapsed => NotificationCategory::OptionCalendar,
        };
    }

    public function groupsAcrossSubjects(): bool
    {
        return true;
    }

    public function addressing(): NotificationAddressing
    {
        return match ($this) {
            self::AlbumPublished, self::ActivityPublished => NotificationAddressing::Everyone,
            self::DataExportReady => NotificationAddressing::Account,
            self::ActivityAwaitingReview => NotificationAddressing::Role,
            self::SignupClosing, self::SignupClosingWithFields => NotificationAddressing::Account,
            self::CompanyRevisionAwaitingReview, self::VacancyRevisionAwaitingReview
                => NotificationAddressing::Role,
            self::BodyInformationRevisionAwaitingReview, self::PollRevisionAwaitingReview
                => NotificationAddressing::Role,
            self::ActivityProposalAwaitingDecision => NotificationAddressing::Role,
            self::ActivityProposalScheduled, self::ActivityProposalDeclined,
            self::ActivityProposalBudgetDue, self::ActivityProposalLapsed => NotificationAddressing::Account,
        };
    }

    /**
     * The route a notification of this kind points at. Callers build the URL themselves, so the notification centre
     * links within the language being read instead of a language frozen when the notification was created.
     */
    public function route(?Firewall $recipient = null): string
    {
        return match ($this) {
            self::AlbumPublished => 'photo/album',
            self::ActivityPublished => 'activity/view',
            self::DataExportReady => 'user_settings_data_export_download',
            self::ActivityAwaitingReview => 'admin/activities/approvals/review',
            self::SignupClosing, self::SignupClosingWithFields => 'activity/view',
            self::CompanyRevisionAwaitingReview => 'admin/career/approvals/company',
            self::VacancyRevisionAwaitingReview => 'admin/career/approvals/vacancy',
            self::BodyInformationRevisionAwaitingReview => 'admin/bodies/approvals/review',
            self::PollRevisionAwaitingReview => 'admin/frontpage/polls/approvals/review',
            self::ActivityProposalAwaitingDecision => 'admin/activities/calendar/decisions/index',
            self::ActivityProposalScheduled, self::ActivityProposalDeclined,
            self::ActivityProposalBudgetDue,
            self::ActivityProposalLapsed => 'admin/activities/calendar/proposal',
        };
    }

    /**
     * Where a run of these points when they are shown as one line: the list they all belong to, since no single one of
     * them is the thing the reader wants.
     */
    public function manyRoute(?Firewall $recipient = null): string
    {
        return match ($this) {
            self::AlbumPublished => 'photo/index',
            self::ActivityPublished => 'activity/index',
            self::ActivityAwaitingReview => 'admin/activities/approvals/index',
            self::SignupClosing, self::SignupClosingWithFields => 'activity/index',
            self::DataExportReady => 'user_settings_data_export_download',
            self::CompanyRevisionAwaitingReview, self::VacancyRevisionAwaitingReview
                => 'admin/career/approvals/index',
            self::BodyInformationRevisionAwaitingReview => 'admin/bodies/approvals/index',
            self::PollRevisionAwaitingReview => 'admin/frontpage/polls/approvals/index',
            self::ActivityProposalAwaitingDecision => 'admin/activities/calendar/decisions/index',
            self::ActivityProposalScheduled, self::ActivityProposalDeclined,
            self::ActivityProposalBudgetDue,
            self::ActivityProposalLapsed => 'admin/activities/calendar/index',
        };
    }

    public function manyMessage(int $count): TranslatableMessage
    {
        return match ($this) {
            self::AlbumPublished => new TranslatableMessage(
                '%count% new photo albums are online.',
                ['%count%' => $count],
            ),
            self::ActivityPublished => new TranslatableMessage(
                '%count% new activities have been published.',
                ['%count%' => $count],
            ),
            self::ActivityAwaitingReview => new TranslatableMessage(
                '%count% activities have been submitted for review.',
                ['%count%' => $count],
            ),
            self::DataExportReady => new TranslatableMessage(
                '%count% data exports you asked for are ready.',
                ['%count%' => $count],
            ),
            self::SignupClosing, self::SignupClosingWithFields => new TranslatableMessage(
                '%count% sign-ups you are on are closing soon.',
                ['%count%' => $count],
            ),
            self::CompanyRevisionAwaitingReview => new TranslatableMessage(
                '%count% company profiles have been submitted for review.',
                ['%count%' => $count],
            ),
            self::VacancyRevisionAwaitingReview => new TranslatableMessage(
                '%count% vacancies have been submitted for review.',
                ['%count%' => $count],
            ),
            self::BodyInformationRevisionAwaitingReview => new TranslatableMessage(
                '%count% bodies have submitted their page for review.',
                ['%count%' => $count],
            ),
            self::PollRevisionAwaitingReview => new TranslatableMessage(
                '%count% polls have been requested.',
                ['%count%' => $count],
            ),
            self::ActivityProposalAwaitingDecision => new TranslatableMessage(
                '%count% bodies are waiting for a day.',
                ['%count%' => $count],
            ),
            self::ActivityProposalScheduled => new TranslatableMessage(
                '%count% of your proposals have been given a day.',
                ['%count%' => $count],
            ),
            self::ActivityProposalDeclined => new TranslatableMessage(
                '%count% of your proposals have been turned down.',
                ['%count%' => $count],
            ),
            self::ActivityProposalBudgetDue => new TranslatableMessage(
                '%count% of the days you have reserved are at risk.',
                ['%count%' => $count],
            ),
            self::ActivityProposalLapsed => new TranslatableMessage(
                '%count% of the days you reserved have been released.',
                ['%count%' => $count],
            ),
        };
    }

    /**
     * @param array<string, string> $context
     *
     * @return array<string, int|string>
     */
    public function routeParameters(
        ?int $subjectId,
        array $context = [],
    ): array {
        if (
            self::SignupClosing === $this
            || self::SignupClosingWithFields === $this
        ) {
            return isset($context['activity'])
                ? ['activity' => $context['activity']]
                : [];
        }

        if (
            self::ActivityProposalScheduled === $this
            || self::ActivityProposalDeclined === $this
            || self::ActivityProposalBudgetDue === $this
            || self::ActivityProposalLapsed === $this
        ) {
            return isset($context['proposal'])
                ? ['proposal' => $context['proposal']]
                : [];
        }

        if (null === $subjectId) {
            return [];
        }

        return match ($this) {
            self::AlbumPublished => [
                'type' => 'album',
                'album' => $subjectId,
            ],
            self::ActivityPublished => ['activity' => $subjectId],
            self::ActivityAwaitingReview, self::CompanyRevisionAwaitingReview,
            self::VacancyRevisionAwaitingReview, self::BodyInformationRevisionAwaitingReview,
            self::PollRevisionAwaitingReview => ['revision' => $subjectId],
            default => [],
        };
    }

    public function linkLabel(): TranslatableMessage
    {
        return match ($this) {
            self::AlbumPublished => new TranslatableMessage('View album'),
            self::ActivityPublished => new TranslatableMessage('View activity'),
            self::DataExportReady => new TranslatableMessage('Download your data'),
            self::SignupClosing, self::SignupClosingWithFields => new TranslatableMessage('View the activity'),
            self::ActivityAwaitingReview, self::CompanyRevisionAwaitingReview,
            self::VacancyRevisionAwaitingReview, self::BodyInformationRevisionAwaitingReview,
            self::PollRevisionAwaitingReview => new TranslatableMessage('Review it'),
            self::ActivityProposalAwaitingDecision => new TranslatableMessage('Decide'),
            self::ActivityProposalScheduled, self::ActivityProposalDeclined,
            self::ActivityProposalBudgetDue,
            self::ActivityProposalLapsed => new TranslatableMessage('View the proposal'),
        };
    }

    public function message(string $name): TranslatableMessage
    {
        return match ($this) {
            self::AlbumPublished => new TranslatableMessage(
                'A new photo album "%name%" is online.',
                ['%name%' => $name],
            ),
            self::ActivityPublished => new TranslatableMessage(
                'A new activity "%name%" has been published.',
                ['%name%' => $name],
            ),
            self::DataExportReady => new TranslatableMessage('The data export you asked for is ready.'),
            self::SignupClosing => new TranslatableMessage(
                'Sign-ups for "%name%" close soon. You will not be able to withdraw after that.',
                ['%name%' => $name],
            ),
            self::SignupClosingWithFields => new TranslatableMessage(
                'Sign-ups for "%name%" close soon. You will not be able to withdraw or change your answers after '
                . 'that.',
                ['%name%' => $name],
            ),
            self::ActivityAwaitingReview => new TranslatableMessage(
                'The activity "%name%" has been submitted for review.',
                ['%name%' => $name],
            ),
            self::CompanyRevisionAwaitingReview => new TranslatableMessage(
                '%name% has submitted a new profile for review.',
                ['%name%' => $name],
            ),
            self::VacancyRevisionAwaitingReview => new TranslatableMessage(
                'The vacancy "%name%" has been submitted for review.',
                ['%name%' => $name],
            ),
            self::BodyInformationRevisionAwaitingReview => new TranslatableMessage(
                '%name% has submitted changes to its page for review.',
                ['%name%' => $name],
            ),
            self::PollRevisionAwaitingReview => new TranslatableMessage(
                'A poll asking "%name%" has been requested.',
                ['%name%' => $name],
            ),
            self::ActivityProposalAwaitingDecision => new TranslatableMessage(
                '"%name%" has been put forward and is waiting for a day.',
                ['%name%' => $name],
            ),
            self::ActivityProposalScheduled => new TranslatableMessage(
                '"%name%" has been given a day. The activity has been started for you and still needs filling in.',
                ['%name%' => $name],
            ),
            self::ActivityProposalDeclined => new TranslatableMessage(
                '"%name%" has been turned down; its days are free again.',
                ['%name%' => $name],
            ),
            self::ActivityProposalBudgetDue => new TranslatableMessage(
                'The day you have reserved for "%name%" is at risk: the board has not recorded a budget for it, or '
                . 'that it needs none.',
                ['%name%' => $name],
            ),
            self::ActivityProposalLapsed => new TranslatableMessage(
                'The day you reserved for "%name%" has been released, because nothing was settled about its '
                . 'budget in time.',
                ['%name%' => $name],
            ),
        };
    }
}
