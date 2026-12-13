<?php

declare(strict_types=1);

namespace App\Service\Photo;

use App\Entity\Activity\Activity;
use App\Entity\Association\AssociationYear;
use App\Entity\Photo\Album;
use App\Entity\Photo\Enums\AlbumBadge;
use App\Entity\Register\Enums\MembershipTypes;
use App\Entity\User\User;
use App\Repository\Photo\AlbumRepository;
use App\Repository\Photo\PhotoRepository;
use App\Security\Photo\AlbumVoter;
use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\SecurityBundle\Security;

use function array_keys;
use function krsort;
use function rsort;
use function stripos;

/**
 * Read access to photo albums for the public browsing pages. Every album that leaves this service has passed the
 * {@see AlbumVoter}, so callers do not repeat the published/graduate checks.
 */
final readonly class AlbumService
{
    public function __construct(
        private AlbumRepository $albumRepository,
        private PhotoRepository $photoRepository,
        private Security $security,
        private ClockInterface $clock,
    ) {
    }

    /**
     * The sub-album and direct-photo counts an overview's album cards need. Both maps are keyed by album id; a missing
     * key means zero. Public overviews pass `$publishedOnly` so draft sub-albums are not counted (the admin overview
     * counts them), and so a graduate's count does not include sub-albums the voter hides from them.
     *
     * @param Album[] $albums
     *
     * @return array{subAlbums: array<int, int>, photos: array<int, int>}
     */
    public function getCardCounts(
        array $albums,
        bool $publishedOnly = false,
    ): array {
        return [
            'subAlbums' => $this->subAlbumCounts(
                $albums,
                $publishedOnly,
            ),
            'photos' => $this->photoRepository->getDirectPhotoCounts($albums),
        ];
    }

    /**
     * One aggregated query for everyone the voter lets open every published album. Only graduates have published
     * sub-albums hidden from them, and their count must not reveal those, so it is taken after the voter has run per
     * sub-album.
     *
     * @param Album[] $albums
     *
     * @return array<int, int>
     */
    private function subAlbumCounts(
        array $albums,
        bool $publishedOnly,
    ): array {
        $user = $this->security->getUser();
        $graduate = $publishedOnly
            && $user instanceof User
            && MembershipTypes::Graduate === $user->member->type;

        if (!$graduate) {
            return $this->albumRepository->getSubAlbumCounts(
                $albums,
                $publishedOnly,
            );
        }

        $counts = [];
        foreach ($this->albumRepository->findPublishedChildrenOf($albums) as $child) {
            if (
                !$this->security->isGranted(
                    AlbumVoter::VIEW,
                    $child,
                )
            ) {
                continue;
            }

            $parent = $child->getParent();
            if (null === $parent?->id) {
                continue;
            }

            $counts[$parent->id] = ($counts[$parent->id] ?? 0) + 1;
        }

        return $counts;
    }

    /**
     * The "New"/"Updated" badge for each of the given album cards, keyed by album id; albums without a badge are
     * absent. "Updated" marks an album with a published descendant created within the week; for a graduate only
     * descendants they may open are counted, so the badge does not reveal an album the voter hides.
     *
     * @param Album[] $albums
     *
     * @return array<int, AlbumBadge>
     */
    public function getCardBadges(array $albums): array
    {
        if ([] === $albums) {
            return [];
        }

        $since = $this->clock->now()->modify('-1 week');

        $cardIds = [];
        foreach ($albums as $album) {
            if (null === $album->id) {
                continue;
            }

            $cardIds[] = $album->id;
        }

        $updated = $this->updatedCardIds(
            $cardIds,
            $since,
        );

        $badges = [];
        foreach ($albums as $album) {
            if (null === $album->id) {
                continue;
            }

            if ($album->getCreatedAt() >= $since) {
                $badges[$album->id] = AlbumBadge::New;
            } elseif (isset($updated[$album->id])) {
                $badges[$album->id] = AlbumBadge::Updated;
            }
        }

        return $badges;
    }

    /**
     * The ids of the given cards that have a published descendant created within the week. The repository walks down
     * from the cards, so only their subtrees are read; a recent descendant a graduate may not open is dropped, so the
     * badge does not reveal an album the voter hides.
     *
     * @param int[] $cardIds
     *
     * @return array<int, true>
     */
    private function updatedCardIds(
        array $cardIds,
        DateTimeImmutable $since,
    ): array {
        $recentByCard = [];
        foreach (
            $this->albumRepository->findRecentPublishedDescendants(
                $cardIds,
                $since,
            ) as $pair
        ) {
            $recentByCard[$pair['rootId']][$pair['descendantId']] = true;
        }

        if ([] === $recentByCard) {
            return [];
        }

        $user = $this->security->getUser();
        // Only graduates have published albums hidden from them.
        $graduate = $user instanceof User && MembershipTypes::Graduate === $user->member->type;

        /** @var array<int, true>|null $viewable null when every recent descendant is visible */
        $viewable = null;
        if ($graduate) {
            $recentIds = [];
            foreach ($recentByCard as $cardDescendants) {
                foreach (array_keys($cardDescendants) as $recentId) {
                    $recentIds[$recentId] = true;
                }
            }

            $viewable = [];
            foreach ($this->albumRepository->findBy(['id' => array_keys($recentIds)]) as $recent) {
                if (
                    !$this->security->isGranted(
                        AlbumVoter::VIEW,
                        $recent,
                    )
                ) {
                    continue;
                }

                $viewable[(int) $recent->id] = true;
            }
        }

        $updated = [];
        foreach ($recentByCard as $cardId => $recentIds) {
            if (null === $viewable) {
                $updated[$cardId] = true;
                continue;
            }

            foreach (array_keys($recentIds) as $recentId) {
                if (isset($viewable[$recentId])) {
                    $updated[$cardId] = true;
                    break;
                }
            }
        }

        return $updated;
    }

    /**
     * The association years (as their first year, e.g. 2024 for '2024-2025') that contain at least one viewable root
     * album, most recent first. Used to populate the year filter on the overview. Only years that actually have an
     * album appear, so the switcher never offers an empty year.
     *
     * @return list<int>
     */
    public function getViewableRootAlbumYears(): array
    {
        // Public browsing is published-only for everyone (drafts appear only in the admin), so the year list is too.
        $years = [];
        foreach ($this->albumRepository->getPublishedRootAlbumStartDates() as $row) {
            $years[AssociationYear::fromDate($row['startDateTime'])->getYear()] = true;
        }

        $years = array_keys($years);
        rsort($years);

        return $years;
    }

    /**
     * The viewable root albums of one association year, grouped by month (keyed 'Y-m', most recent month first) so the
     * overview can print a month divider before each group. An optional search narrows the albums to those whose name
     * contains it. Only published albums are surfaced (drafts appear only in the admin, even for the board); graduates
     * only see the albums the voter allows them.
     *
     * @return array<string, Album[]>
     */
    public function getViewableRootAlbumsByMonth(
        int $year,
        ?string $search = null,
    ): array {
        $associationYear = AssociationYear::fromYear($year);
        $albums = $this->albumRepository->getAlbumsInDateRange(
            $associationYear->getStartDate(),
            $associationYear->getEndDate(),
        );

        return $this->bucketViewableAlbumsByMonth(
            $albums,
            $search,
        );
    }

    /**
     * The viewable root albums whose name matches the search, across every association year, grouped by month (keyed
     * 'Y-m', most recent month first) for the cross-year album search page. The repository restricts to published,
     * dated, root albums; the voter still runs per album for the graduate rule.
     *
     * @return array<string, Album[]>
     */
    public function searchViewableAlbums(string $search): array
    {
        // The name match already ran in SQL, so no further search filter is applied while bucketing.
        return $this->bucketViewableAlbumsByMonth(
            $this->albumRepository->searchPublishedAlbums($search),
            null,
        );
    }

    /**
     * Keep only the albums the current user may view (published, plus the graduate rule via {@see AlbumVoter}),
     * optionally narrowing to those whose name contains $search, and bucket them by month (keyed 'Y-m') preserving the
     * given order.
     *
     * @param Album[] $albums
     *
     * @return array<string, Album[]>
     */
    private function bucketViewableAlbumsByMonth(
        array $albums,
        ?string $search,
    ): array {
        $grouped = [];
        foreach ($albums as $album) {
            $start = $album->startDateTime;
            if (
                null === $start
                || !$this->security->isGranted(
                    AlbumVoter::VIEW,
                    $album,
                )
            ) {
                continue;
            }

            if (
                null !== $search
                && '' !== $search
                && false === stripos(
                    $album->name,
                    $search,
                )
            ) {
                continue;
            }

            $grouped[$start->format('Y-m')][] = $album;
        }

        return $grouped;
    }

    /**
     * Every root album grouped by association year (keyed by the year's first number, most recent year first) for the
     * board admin overview. Unlike the public overview this is not split by month and always includes unpublished
     * albums; albums without a start date are gathered under the 0 key, which sorts last.
     *
     * @return array<int, Album[]>
     */
    public function getRootAlbumsByYear(): array
    {
        $grouped = [];
        foreach ($this->albumRepository->findRootAlbums() as $album) {
            $start = $album->startDateTime;
            $year = null === $start
                ? 0
                : AssociationYear::fromDate($start)->getYear();

            $grouped[$year][] = $album;
        }

        krsort($grouped);

        return $grouped;
    }

    /**
     * The album with this id if it exists and the current user may view it, otherwise null (the controller turns that
     * into a 404, so a hidden album's existence is not leaked).
     */
    public function findViewableAlbum(int $id): ?Album
    {
        $album = $this->albumRepository->find($id);
        if (
            null === $album
            || !$this->security->isGranted(
                AlbumVoter::VIEW,
                $album,
            )
        ) {
            return null;
        }

        return $album;
    }

    /**
     * The sub-albums of an album that the current user may view. Each is checked individually because a graduate may be
     * allowed into some sub-albums but not their siblings.
     *
     * @return Album[]
     */
    public function getViewableChildren(Album $album): array
    {
        return $this->filterViewable($album->getChildren()->toArray());
    }

    /**
     * @return Album[]
     */
    public function getViewableActivityAlbums(Activity $activity): array
    {
        return $this->filterViewable($this->albumRepository->findPublishedByActivity($activity));
    }

    /**
     * @param Album[] $albums
     *
     * @return Album[]
     */
    private function filterViewable(array $albums): array
    {
        $viewable = [];
        foreach ($albums as $album) {
            if (
                !$this->security->isGranted(
                    AlbumVoter::VIEW,
                    $album,
                )
            ) {
                continue;
            }

            $viewable[] = $album;
        }

        return $viewable;
    }
}
