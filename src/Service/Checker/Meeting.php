<?php

declare(strict_types=1);

namespace App\Service\Checker;

use App\Entity\Register\Meeting as MeetingModel;
use App\Repository\Register\MeetingRepository;

use function array_map;

class Meeting
{
    public function __construct(private readonly MeetingRepository $meetingRepository)
    {
    }

    /**
     * @return MeetingModel[]
     */
    public function getAllMeetings(): array
    {
        $meetings = $this->meetingRepository->findAllWithDecisionCount();

        // The repository returns each meeting together with its decision count; keep only the meeting.
        return array_map(
            static function ($object) {
                return $object[0];
            },
            $meetings,
        );
    }

    public function getLastMeeting(): ?MeetingModel
    {
        return $this->meetingRepository->findLast();
    }
}
