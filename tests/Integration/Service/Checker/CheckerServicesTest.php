<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service\Checker;

use App\Entity\Register\Meeting as MeetingModel;
use App\Service\Checker\Body;
use App\Service\Checker\Installation;
use App\Service\Checker\Meeting;
use App\Tests\Integration\DatabaseTestCase;

use function array_keys;
use function array_values;

/**
 * The three register views the checker reads: the meetings themselves, the bodies that exist after one, and who is
 * installed in them. The body and installation sets span the whole register up to a meeting, so each is memoised for
 * the meeting it was computed for and dropped again when the checker moves on.
 */
final class CheckerServicesTest extends DatabaseTestCase
{
    public function testTheMeetingsCanBeListedAndTheLastOneFound(): void
    {
        $meetings = self::getContainer()->get(Meeting::class);

        $all = $meetings->getAllMeetings();
        self::assertNotEmpty($all);
        self::assertContainsOnlyInstancesOf(
            MeetingModel::class,
            $all,
        );

        $last = $meetings->getLastMeeting();
        self::assertInstanceOf(
            MeetingModel::class,
            $last,
        );
    }

    public function testTheBodiesOfAMeetingAreComputedOnceAndCanBeForgotten(): void
    {
        $bodies = self::getContainer()->get(Body::class);
        $meeting = $this->lastMeeting();

        $foundations = $bodies->getAllBodyFoundations($meeting);
        // A memo for the same meeting is returned without querying again.
        self::assertSame(
            $foundations,
            $bodies->getAllBodyFoundations($meeting),
        );

        self::assertSame(
            array_keys($foundations),
            $bodies->getAllBodies($meeting),
        );
        self::assertIsArray($bodies->getBodiesCreatedAtMeeting($meeting));

        $bodies->reset();
        self::assertSame(
            $foundations,
            $bodies->getAllBodyFoundations($meeting),
        );
    }

    public function testTheInstallationsOfAMeetingAreComputedOnceAndCanBeForgotten(): void
    {
        $installations = self::getContainer()->get(Installation::class);
        $meeting = $this->lastMeeting();

        $installed = $installations->getAllInstallations($meeting);
        self::assertSame(
            $installed,
            $installations->getAllInstallations($meeting),
        );

        $roles = $installations->getCurrentRolesPerBody($meeting);
        self::assertNotEmpty($roles);
        foreach ($roles as $perMember) {
            self::assertNotEmpty($perMember);
        }

        // Every installation counted once, under its body, member and function.
        self::assertSame(
            array_values($installed),
            $this->flatten($roles),
        );

        $installations->reset();
        self::assertSame(
            $installed,
            $installations->getAllInstallations($meeting),
        );
    }

    /**
     * @param array<string, array<int, array<string, object>>> $roles
     *
     * @return list<object>
     */
    private function flatten(array $roles): array
    {
        $all = [];
        foreach ($roles as $members) {
            foreach ($members as $byFunction) {
                foreach ($byFunction as $installation) {
                    $all[] = $installation;
                }
            }
        }

        return $all;
    }

    private function lastMeeting(): MeetingModel
    {
        $meeting = self::getContainer()->get(Meeting::class)->getLastMeeting();
        self::assertInstanceOf(
            MeetingModel::class,
            $meeting,
            'The seed is expected to contain a meeting.',
        );

        return $meeting;
    }
}
