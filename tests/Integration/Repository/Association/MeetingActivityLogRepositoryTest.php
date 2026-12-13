<?php

declare(strict_types=1);

namespace App\Tests\Integration\Repository\Association;

use App\Entity\Association\Meeting;
use App\Entity\Association\MeetingActivityLog;
use App\Entity\Association\MeetingMinutes;
use App\Entity\Register\Enums\MeetingTypes;
use App\Repository\Association\MeetingActivityLogRepository;
use App\Tests\Integration\DatabaseTestCase;
use Override;

use function array_map;

final class MeetingActivityLogRepositoryTest extends DatabaseTestCase
{
    private MeetingActivityLogRepository $repository;

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->repository = self::getContainer()->get(MeetingActivityLogRepository::class);
    }

    public function testMeetingFeedListsNewestFirst(): void
    {
        $minutes = $this->entityManager->getRepository(MeetingMinutes::class)->findAll();
        self::assertCount(
            1,
            $minutes,
        );
        $meeting = $this->entityManager->find(
            Meeting::class,
            [
                'type' => MeetingTypes::ALV,
                'number' => $minutes[0]->meeting->number + 2,
            ],
        );
        self::assertNotNull($meeting);

        $entries = $this->repository->findRecentForMeeting($meeting);

        self::assertSame(
            [
                'Committee budgets',
                '7b Budget explanation',
                'Agenda',
                'Budget (v2.1)',
                '7a Budget',
            ],
            array_map(
                static fn (MeetingActivityLog $entry) => $entry->subject,
                $entries,
            ),
        );
    }

    public function testLibraryFeedOnlyContainsEntriesWithoutAMeeting(): void
    {
        $entries = $this->repository->findRecentForLibrary();

        self::assertNotEmpty($entries);
        foreach ($entries as $entry) {
            self::assertNull($entry->meeting);
        }
    }
}
