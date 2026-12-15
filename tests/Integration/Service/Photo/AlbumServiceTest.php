<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service\Photo;

use App\DataFixtures\Photo\PhotoFixture;
use App\Entity\Association\AssociationYear;
use App\Entity\Photo\Album;
use App\Entity\Photo\Enums\AlbumBadge;
use App\Entity\User\Enums\UserRoles;
use App\Entity\User\User;
use App\Repository\Photo\AlbumRepository;
use App\Service\Photo\AlbumService;
use App\Tests\Integration\DatabaseTestCase;
use DateTimeImmutable;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

use function array_map;
use function array_merge;
use function array_values;
use function intval;

/**
 * The album browsing service must only ever show albums the current user may view: members see published albums,
 * board and admins also see unpublished ones, and every album (including sub-albums) passes the album voter.
 */
final class AlbumServiceTest extends DatabaseTestCase
{
    public function testMemberSeesPublishedRootAlbumsButNotUnpublishedOnes(): void
    {
        $this->authenticate(
            8030,
            UserRoles::Member,
        );

        // The fixture albums are all in the same association year, so they can be found together.
        $names = $this->albumNamesForYearOf($this->albumRepository()->findOneBy(['name' => 'Gala 2024']));

        self::assertContains(
            'Gala 2024',
            $names,
        );
        self::assertContains(
            'Trip 2024',
            $names,
        );
        self::assertNotContains(
            'Draft Album',
            $names,
            'A member must not see an unpublished album.',
        );
    }

    public function testBoardDoesNotSeeUnpublishedRootAlbumsInBrowsing(): void
    {
        $this->authenticate(
            8025,
            UserRoles::Board,
        );

        // Drafts are admin-only, so the public overview omits them even for the board (to avoid confusion).
        $names = $this->albumNamesForYearOf($this->albumRepository()->findOneBy(['published' => false]));

        self::assertNotContains(
            'Draft Album',
            $names,
        );
    }

    public function testYearsRunFromNewestToOldestAlbum(): void
    {
        $this->authenticate(
            8030,
            UserRoles::Member,
        );

        $years = $this->service()->getViewableRootAlbumYears();

        self::assertNotEmpty($years);
        // The years that have albums, newest first: each entry is strictly smaller than the one before it.
        $previous = null;
        foreach ($years as $year) {
            if (null !== $previous) {
                self::assertLessThan(
                    $previous,
                    $year,
                );
            }

            $previous = $year;
        }
    }

    public function testFindViewableAlbumRejectsAnUnpublishedAlbumForAMember(): void
    {
        $this->authenticate(
            8030,
            UserRoles::Member,
        );
        $draft = $this->albumRepository()->findOneBy(['published' => false]);
        self::assertInstanceOf(
            Album::class,
            $draft,
            'The seed is expected to contain an unpublished album.',
        );

        self::assertNull($this->service()->findViewableAlbum((int) $draft->id));
    }

    public function testBoardCannotFindAnUnpublishedAlbumThroughBrowsing(): void
    {
        $this->authenticate(
            8025,
            UserRoles::Board,
        );
        $draft = $this->albumRepository()->findOneBy(['published' => false]);
        self::assertInstanceOf(
            Album::class,
            $draft,
            'The seed is expected to contain an unpublished album.',
        );

        // The public album page 404s on a draft even for the board; it is reached via the admin section instead.
        self::assertNull($this->service()->findViewableAlbum((int) $draft->id));
    }

    public function testSearchNarrowsTheAlbumsToNameMatches(): void
    {
        $this->authenticate(
            8030,
            UserRoles::Member,
        );
        $gala = $this->albumRepository()->findOneBy(['name' => 'Gala 2024']);
        self::assertInstanceOf(
            Album::class,
            $gala,
        );
        $start = $gala->startDateTime;
        self::assertInstanceOf(
            DateTimeImmutable::class,
            $start,
        );

        $byMonth = $this->service()->getViewableRootAlbumsByMonth(
            AssociationYear::fromDate($start)->getYear(),
            'Trip',
        );
        $names = array_map(
            static fn (Album $album): string => $album->name,
            array_merge(...array_values($byMonth)),
        );

        self::assertContains(
            'Trip 2024',
            $names,
        );
        self::assertNotContains(
            'Gala 2024',
            $names,
        );
    }

    public function testViewableChildrenReturnsThePublishedSubAlbums(): void
    {
        $this->authenticate(
            8030,
            UserRoles::Member,
        );
        $gala = $this->albumRepository()->findOneBy(['name' => 'Gala 2024']);
        self::assertInstanceOf(
            Album::class,
            $gala,
            'The seed is expected to contain the Gala album.',
        );

        self::assertCount(
            2,
            $this->service()->getViewableChildren($gala),
        );
    }

    public function testViewableChildrenAreOrderedByTheirStartDate(): void
    {
        $this->authenticate(
            8030,
            UserRoles::Member,
        );
        $gala = $this->albumRepository()->findOneBy(['name' => 'Gala 2024']);
        self::assertInstanceOf(
            Album::class,
            $gala,
            'The seed is expected to contain the Gala album.',
        );

        // The afterparty starts four hours after the dinner, so a chronological listing puts the dinner first.
        self::assertSame(
            [
                'Gala 2024 - Dinner',
                'Gala 2024 - Afterparty',
            ],
            array_map(
                static fn (Album $album): string => $album->name,
                $this->service()->getViewableChildren($gala),
            ),
        );
    }

    public function testCardCountsCountDraftSubAlbumsOnlyForTheAdmin(): void
    {
        $gala = $this->albumRepository()->findOneBy(['name' => 'Gala 2024']);
        self::assertInstanceOf(
            Album::class,
            $gala,
            'The seed is expected to contain the Gala album.',
        );

        // Gala has two published sub-albums (Dinner, Afterparty) and one draft.
        $galaId = intval($gala->id);
        self::assertSame(
            2,
            $this->service()->getCardCounts(
                [$gala],
                true,
            )['subAlbums'][$galaId],
            'The public count must omit the draft sub-album.',
        );
        self::assertSame(
            3,
            $this->service()->getCardCounts([$gala])['subAlbums'][$galaId],
            'The admin count includes the draft sub-album.',
        );
        self::assertSame(
            2,
            $gala->getPublishedAlbumCount(),
        );
        self::assertSame(
            3,
            $gala->getAlbumCount(),
        );
    }

    public function testGraduatesDoNotCountSubAlbumsTheyCannotOpen(): void
    {
        // Weekend and Saturday start together; Sunday starts a week later. Ending the membership a day after the
        // Weekend leaves Sunday hidden, and its number must not appear on the parent's card.
        $this->pinMembershipEnd(
            PhotoFixture::GRADUATE_TAGGED_NOWHERE,
            $this->albumStart('Weekend')->modify('+1 day'),
        );
        $this->authenticate(
            PhotoFixture::GRADUATE_TAGGED_NOWHERE,
            UserRoles::Graduate,
        );

        $weekend = $this->reloadAlbum('Weekend');
        $weekendId = intval($weekend->id);
        self::assertSame(
            1,
            $this->service()->getCardCounts(
                [$weekend],
                true,
            )['subAlbums'][$weekendId],
            'Sunday starts after the membership ended, so it must not be counted.',
        );

        $this->pinMembershipEnd(
            PhotoFixture::GRADUATE_TAGGED_NOWHERE,
            $this->albumStart('Weekend - Sunday')->modify('+1 day'),
        );
        $this->authenticate(
            PhotoFixture::GRADUATE_TAGGED_NOWHERE,
            UserRoles::Graduate,
        );

        self::assertSame(
            2,
            $this->service()->getCardCounts(
                [$this->reloadAlbum('Weekend')],
                true,
            )['subAlbums'][$weekendId],
            'With both sub-albums inside the membership, both are counted.',
        );
    }

    public function testAParentCardIsMarkedUpdatedWhenAPublishedSubAlbumIsRecent(): void
    {
        $this->freezeClockAtBadgeWeek();
        $this->authenticate(
            8030,
            UserRoles::Member,
        );

        $weekend = $this->reloadAlbum('Weekend');

        self::assertSame(
            [(int) $weekend->id => AlbumBadge::Updated],
            $this->service()->getCardBadges([$weekend]),
        );
    }

    public function testAnAlbumCreatedWithinTheWeekIsMarkedNewRatherThanUpdated(): void
    {
        $this->freezeClockAtBadgeWeek();
        $this->authenticate(
            8030,
            UserRoles::Member,
        );

        $talentShow = $this->reloadAlbum('Talent Show');

        self::assertSame(
            [(int) $talentShow->id => AlbumBadge::New],
            $this->service()->getCardBadges([$talentShow]),
        );
    }

    public function testADraftSubAlbumDoesNotBadgeItsParent(): void
    {
        $this->freezeClockAtBadgeWeek();
        $this->authenticate(
            8030,
            UserRoles::Member,
        );

        self::assertSame(
            [],
            $this->service()->getCardBadges([$this->reloadAlbum('Open Day')]),
        );
    }

    public function testAPublishedAlbumBelowADraftDoesNotBadgeItsAncestors(): void
    {
        $this->freezeClockAtBadgeWeek();
        $this->authenticate(
            8030,
            UserRoles::Member,
        );

        self::assertSame(
            [],
            $this->service()->getCardBadges([$this->reloadAlbum('Day Trip')]),
        );
    }

    public function testAPublishedAlbumBelowAPublishedSubAlbumBadgesTheRoot(): void
    {
        $this->freezeClockAtBadgeWeek();
        $this->authenticate(
            8030,
            UserRoles::Member,
        );

        $reunion = $this->reloadAlbum('Reunion');

        self::assertSame(
            [(int) $reunion->id => AlbumBadge::Updated],
            $this->service()->getCardBadges([$reunion]),
        );
    }

    public function testAGraduateIsNotToldAboutASubAlbumTheyCannotOpen(): void
    {
        // The Sunday album starts after the membership ends, and the graduate is tagged nowhere.
        $this->pinMembershipEnd(
            PhotoFixture::GRADUATE_TAGGED_NOWHERE,
            $this->albumStart('Weekend')->modify('+2 days'),
        );
        $this->freezeClockAtBadgeWeek();
        $this->authenticate(
            PhotoFixture::GRADUATE_TAGGED_NOWHERE,
            UserRoles::Graduate,
        );

        self::assertSame(
            [],
            $this->service()->getCardBadges([$this->reloadAlbum('Weekend')]),
        );
    }

    public function testAGraduateGetsTheBadgeForASubAlbumTheyCanOpen(): void
    {
        $this->pinMembershipEnd(
            PhotoFixture::GRADUATE_TAGGED_NOWHERE,
            $this->albumStart('Weekend - Sunday')->modify('+1 day'),
        );
        $this->freezeClockAtBadgeWeek();
        $this->authenticate(
            PhotoFixture::GRADUATE_TAGGED_NOWHERE,
            UserRoles::Graduate,
        );

        $weekend = $this->reloadAlbum('Weekend');

        self::assertSame(
            [(int) $weekend->id => AlbumBadge::Updated],
            $this->service()->getCardBadges([$weekend]),
        );
    }

    /**
     * Two days after the badge tree's additions, which leaves the parents outside the week.
     */
    private function freezeClockAtBadgeWeek(): void
    {
        self::getContainer()->set(
            'clock',
            new MockClock($this->albumStart('Weekend - Sunday')->modify('+2 days')),
        );
    }

    private function albumStart(string $name): DateTimeImmutable
    {
        $start = $this->reloadAlbum($name)->startDateTime;
        self::assertInstanceOf(
            DateTimeImmutable::class,
            $start,
        );

        return $start;
    }

    private function pinMembershipEnd(
        int $lidnr,
        DateTimeImmutable $endsOn,
    ): void {
        $this->entityManager->getConnection()->update(
            'Member',
            ['membershipEndsOn' => $endsOn->format('Y-m-d H:i:s')],
            ['lidnr' => $lidnr],
        );
        $this->entityManager->clear();
    }

    private function reloadAlbum(string $name): Album
    {
        $album = $this->albumRepository()->findOneBy(['name' => $name]);
        self::assertInstanceOf(
            Album::class,
            $album,
            'The seed is expected to contain the album.',
        );

        return $album;
    }

    /**
     * The names of the viewable root albums that fall in the same association year as the given album.
     *
     * @return string[]
     */
    private function albumNamesForYearOf(?Album $album): array
    {
        self::assertInstanceOf(
            Album::class,
            $album,
            'The seed is expected to contain the album.',
        );
        $start = $album->startDateTime;
        self::assertInstanceOf(
            DateTimeImmutable::class,
            $start,
        );

        $byMonth = $this->service()->getViewableRootAlbumsByMonth(AssociationYear::fromDate($start)->getYear());

        return array_map(
            static fn (Album $album): string => $album->name,
            array_merge(...array_values($byMonth)),
        );
    }

    private function service(): AlbumService
    {
        return self::getContainer()->get(AlbumService::class);
    }

    private function albumRepository(): AlbumRepository
    {
        return self::getContainer()->get(AlbumRepository::class);
    }

    private function authenticate(
        int $lidnr,
        UserRoles $role,
    ): void {
        $user = $this->entityManager->getRepository(User::class)->find($lidnr);
        self::assertInstanceOf(
            User::class,
            $user,
            'The seed is expected to contain a user for the member.',
        );

        self::getContainer()->get('security.token_storage')->setToken(
            new UsernamePasswordToken(
                $user,
                'main',
                [$role->value],
            ),
        );
    }
}
