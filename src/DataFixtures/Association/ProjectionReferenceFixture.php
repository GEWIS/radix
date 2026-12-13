<?php

declare(strict_types=1);

namespace App\DataFixtures\Association;

use App\DataFixtures\Register\MeetingScheduleFixture;
use App\Entity\Association\Meeting;
use App\Entity\Association\Member;
use App\Entity\Association\Organ;
use App\Entity\Register\Enums\MeetingTypes;
use DateTimeImmutable;
use Doctrine\Bundle\FixturesBundle\Fixture;
use Doctrine\Bundle\FixturesBundle\FixtureGroupInterface;
use Doctrine\Persistence\ObjectManager;
use LogicException;
use Override;

use function array_filter;
use function count;
use function sprintf;
use function usort;

/**
 * Provides the rest of the application fixtures with the members, meetings and bodies that were replayed out of
 * the register.
 *
 * Nothing here writes anything. Members are not seeded into the projection, they are derived from the register:
 * `app:fixtures:load` replays it before this group is loaded, so by the time this runs every member already exists.
 * What they do not have is fixture references, because a reference exists only for as long as the executor that made
 * it, and the replay is not one.
 *
 * So this looks them up and names them `member-<lidnr>`, which is what the fixtures hanging off them have always
 * called them. Their numbers are fixed by {@see \App\DataFixtures\Member\MemberPopulationFixture} for this reason.
 */
final class ProjectionReferenceFixture extends Fixture implements FixtureGroupInterface
{
    /**
     * The bodies the application fixtures need, by the abbreviation their founding decision gave them.
     *
     * A mapping rather than a definition: rename one in {@see \App\DataFixtures\Register\OrganDecisionFixture} and
     * this is where it has to be followed.
     */
    private const array ORGANS = [
        'organ-getest' => 'GETÉST',
        'organ-keur' => 'KEUR',
        'organ-kcc' => 'KCC',
        'organ-bac' => 'BAC',
    ];

    // Members whose number the register draws from a sequence, so the seeds name them by what stays the same.
    private const array MEMBERS = [
        'member-spring-master' => 'springmaster@example.com',
        'member-autumn-external' => 'autumnexternal@example.com',
    ];

    #[Override]
    public function load(ObjectManager $manager): void
    {
        $this->members($manager);
        $this->organs($manager);
        $this->meetings($manager);
    }

    private function members(ObjectManager $manager): void
    {
        $repository = $manager->getRepository(Member::class);

        foreach ($repository->findAll() as $member) {
            $this->addReference(
                sprintf(
                    'member-%d',
                    $member->lidnr,
                ),
                $member,
            );
        }

        foreach (self::MEMBERS as $reference => $email) {
            $member = $repository->findOneBy(['email' => $email]);

            if (null === $member) {
                throw new LogicException(sprintf(
                    'The replay produced no member with the address "%s", which the application fixtures call "%s".',
                    $email,
                    $reference,
                ));
            }

            $this->addReference(
                $reference,
                $member,
            );
        }
    }

    /**
     * The bodies, and the ones that have been abrogated.
     *
     * Two may share an abbreviation, because one was founded after the other had been abrogated. That is exactly what
     * the fixtures that need a "former" body rely on, so they are told apart by whether the replay gave them an
     * abrogation date.
     */
    private function organs(ObjectManager $manager): void
    {
        $repository = $manager->getRepository(Organ::class);

        foreach (self::ORGANS as $reference => $abbreviation) {
            $standing = null;
            $abrogated = null;

            foreach ($repository->findBy(['abbr' => $abbreviation]) as $organ) {
                if (null === $organ->abrogationDate) {
                    $standing = $organ;
                } else {
                    $abrogated = $organ;
                }
            }

            if (null === $standing) {
                throw new LogicException(sprintf(
                    'The replay produced no body abbreviated "%s" that is still standing, which the application'
                    . ' fixtures call "%s". A body comes from the decision that founded it, so it is the register that'
                    . ' is missing it.',
                    $abbreviation,
                    $reference,
                ));
            }

            $this->addReference(
                $reference,
                $standing,
            );

            if (null === $abrogated) {
                continue;
            }

            $this->addReference(
                $reference . '-former',
                $abrogated,
            );
        }
    }

    /**
     * The meetings, each by its number and the ones that matter by the part they play relative to today.
     */
    private function meetings(ObjectManager $manager): void
    {
        $repository = $manager->getRepository(Meeting::class);

        foreach ($repository->findAll() as $meeting) {
            $this->addReference(
                sprintf(
                    'meeting-%s-%d',
                    $meeting->type->value,
                    $meeting->number,
                ),
                $meeting,
            );
        }

        $today = new DateTimeImmutable('today');

        foreach (
            [
                [
                    MeetingTypes::ALV,
                    'gmm',
                    MeetingScheduleFixture::FIRST_GMM_NUMBER,
                ],
                [
                    MeetingTypes::VV,
                    'cm',
                    MeetingScheduleFixture::FIRST_CM_NUMBER,
                ],
            ] as [$type, $name, $firstOfCalendar]
        ) {
            // Only the calendar's own meetings have these names. A board's or a body's history was written at
            // meetings that reach much further back and are numbered below the calendar, and "the last meeting
            // that has taken place" means the last one on the calendar rather than the last thing decided anywhere.
            [
                $past, $upcoming
            ] = $this->split(
                array_filter(
                    $repository->findBy(['type' => $type]),
                    static fn (Meeting $meeting): bool => $meeting->number >= $firstOfCalendar,
                ),
                $today,
            );

            $this->name(
                sprintf(
                    'meeting-%s-processing',
                    $name,
                ),
                $past,
                -1,
            );
            $this->name(
                sprintf(
                    'meeting-%s-complete',
                    $name,
                ),
                $past,
                -2,
            );
            $this->name(
                sprintf(
                    'meeting-%s-past',
                    $name,
                ),
                $past,
                -1,
            );
            $this->name(
                sprintf(
                    'meeting-%s-upcoming',
                    $name,
                ),
                $upcoming,
                0,
            );
            $this->name(
                sprintf(
                    'meeting-%s-upcoming-2',
                    $name,
                ),
                $upcoming,
                1,
            );
        }
    }

    /**
     * Meetings of one kind, oldest first, split into those that have taken place and those still to come.
     *
     * @param Meeting[] $meetings
     *
     * @return array{0: Meeting[], 1: Meeting[]}
     */
    private function split(
        array $meetings,
        DateTimeImmutable $today,
    ): array {
        usort(
            $meetings,
            static fn (Meeting $a, Meeting $b): int => $a->date <=> $b->date,
        );

        $past = [];
        $upcoming = [];

        foreach ($meetings as $meeting) {
            if ($meeting->date < $today) {
                $past[] = $meeting;
            } else {
                $upcoming[] = $meeting;
            }
        }

        return [
            $past,
            $upcoming,
        ];
    }

    /**
     * Name one meeting out of a run of them, counted from the end when the offset is negative.
     *
     * @param Meeting[] $meetings
     */
    private function name(
        string $reference,
        array $meetings,
        int $offset,
    ): void {
        $index = $offset < 0
            ? count($meetings) + $offset
            : $offset;

        if (!isset($meetings[$index])) {
            return;
        }

        $this->addReference(
            $reference,
            $meetings[$index],
        );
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
