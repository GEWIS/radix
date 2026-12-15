<?php

declare(strict_types=1);

namespace App\DataFixtures\Association;

use App\DataFixtures\User\UserFixture;
use App\Entity\Association\Enums\MeetingActivityVerbs;
use App\Entity\Association\Meeting;
use App\Entity\Association\MeetingActivityLog;
use App\Entity\User\User;
use DateTimeImmutable;
use Doctrine\Bundle\FixturesBundle\Fixture;
use Doctrine\Bundle\FixturesBundle\FixtureGroupInterface;
use Doctrine\Common\DataFixtures\DependentFixtureInterface;
use Doctrine\Persistence\ObjectManager;
use Override;

/**
 * A small activity feed for the upcoming GMM plus one library entry that belongs to no meeting.
 */
class MeetingActivityLogFixture extends Fixture implements DependentFixtureInterface, FixtureGroupInterface
{
    #[Override]
    public function load(ObjectManager $manager): void
    {
        $actor = $this->getReference(
            'user-8000',
            User::class,
        );
        $meeting = $this->getReference(
            'meeting-gmm-upcoming',
            Meeting::class,
        );

        $entries = [
            [
                MeetingActivityVerbs::PointCreated,
                '7a Budget',
                '-3 days',
            ],
            [
                MeetingActivityVerbs::DocumentUploaded,
                'Budget (v2.1)',
                '-2 days',
            ],
            [
                MeetingActivityVerbs::PointUpdated,
                '7b Budget explanation',
                '-1 day',
            ],
            [
                MeetingActivityVerbs::DiscussionDeadlineUpdated,
                'Agenda',
                '-30 hours',
            ],
            [
                MeetingActivityVerbs::CommentThreadLocked,
                'Committee budgets',
                '-20 hours',
            ],
        ];

        foreach ($entries as [$verb, $subject, $moment]) {
            $entry = new MeetingActivityLog();
            $entry->actor = $actor;
            $entry->meeting = $meeting;
            $entry->verb = $verb;
            $entry->subject = $subject;
            $entry->createdAt = new DateTimeImmutable($moment);

            $manager->persist($entry);
        }

        $libraryEntry = new MeetingActivityLog();
        $libraryEntry->actor = $actor;
        $libraryEntry->verb = MeetingActivityVerbs::ReferenceDocumentCreated;
        $libraryEntry->subject = 'Scenarios and Procedures';
        $libraryEntry->createdAt = new DateTimeImmutable('-4 weeks');

        $manager->persist($libraryEntry);
        $manager->flush();
    }

    /**
     * @return class-string<Fixture>[]
     */
    #[Override]
    public function getDependencies(): array
    {
        return [
            ProjectionReferenceFixture::class,
            UserFixture::class,
        ];
    }

    /**
     * @return string[]
     */
    #[Override]
    public static function getGroups(): array
    {
        return ['application'];
    }
}
