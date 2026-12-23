<?php

declare(strict_types=1);

namespace App\Tests\Entity\Application\Enums;

use App\Entity\Application\Enums\NotificationAddressing;
use App\Entity\Application\Enums\NotificationType;
use PHPUnit\Framework\TestCase;

use function array_filter;
use function array_values;

/**
 * The enum contains everything a notification says, so a kind wired up wrongly would otherwise only show in a broken
 * notification centre. These pin the parts that are easy to get wrong when a kind is added.
 */
final class NotificationTypeTest extends TestCase
{
    /**
     * Only what a member can be notified about themselves belongs in the always-on list on the settings page; what
     * goes to a role is that role's work queue, not their preferences.
     */
    public function testEachKindIsAddressedExactlyOneWay(): void
    {
        self::assertSame(
            [
                NotificationType::AlbumPublished,
                NotificationType::ActivityPublished,
            ],
            $this->addressedTo(NotificationAddressing::Everyone),
        );
        self::assertSame(
            [
                NotificationType::ActivityAwaitingReview,
                NotificationType::CompanyRevisionAwaitingReview,
                NotificationType::VacancyRevisionAwaitingReview,
                NotificationType::BodyInformationRevisionAwaitingReview,
                NotificationType::PollRevisionAwaitingReview,
                NotificationType::ActivityProposalAwaitingDecision,
            ],
            $this->addressedTo(NotificationAddressing::Role),
        );
        self::assertNotContains(
            NotificationType::ActivityAwaitingReview,
            $this->addressedTo(NotificationAddressing::Account),
        );
    }

    /**
     * @return list<NotificationType>
     */
    private function addressedTo(NotificationAddressing $addressing): array
    {
        return array_values(array_filter(
            NotificationType::cases(),
            static fn (NotificationType $type): bool => $addressing === $type->addressing(),
        ));
    }

    public function testOnlyTheKindsMeantForEveryoneAreOfferedAsEmailTopics(): void
    {
        self::assertSame(
            [
                NotificationType::AlbumPublished,
                NotificationType::ActivityPublished,
            ],
            $this->broadcast(),
        );
    }

    /**
     * @return list<NotificationType>
     */
    private function broadcast(): array
    {
        return array_values(array_filter(
            NotificationType::cases(),
            static fn (NotificationType $type): bool => NotificationAddressing::Everyone === $type->addressing(),
        ));
    }
}
