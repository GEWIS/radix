<?php

declare(strict_types=1);

namespace App\Repository\Photo;

use App\Entity\Activity\Activity;
use App\Entity\Photo\Album;
use DateTimeImmutable;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Tools\Pagination\Paginator;
use Doctrine\Persistence\ManagerRegistry;
use SortDirection;

use function addcslashes;
use function intval;

/**
 * @extends ServiceEntityRepository<Album>
 */
class AlbumRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct(
            $registry,
            Album::class,
        );
    }

    /**
     * Gets all root albums with a start date between the specified dates.
     *
     * @param DateTimeImmutable $start start date and time
     * @param DateTimeImmutable $end   end date and time
     *
     * @return Album[]
     */
    public function getAlbumsInDateRange(
        DateTimeImmutable $start,
        DateTimeImmutable $end,
        bool $onlyPublished = true,
    ): array {
        $qb = $this->createQueryBuilder('a');
        $qb->where('a.parent IS NULL')
            ->andWhere('a.startDateTime BETWEEN :start AND :end')
            ->setParameter(
                'start',
                $start,
                Types::DATETIME_IMMUTABLE,
            )
            ->setParameter(
                'end',
                $end,
                Types::DATETIME_IMMUTABLE,
            )
            ->orderBy(
                'a.startDateTime',
                SortDirection::Descending,
            );

        if ($onlyPublished) {
            $qb->andWhere('a.published = TRUE');
        }

        return $qb->getQuery()->getResult();
    }

    /**
     * Root albums whose name matches a fragment, across every association year, for the public cross-year search. Only
     * published, dated albums are returned (the album voter still runs per result for the graduate rule). Newest first,
     * and capped so the per-album voter pass stays bounded.
     *
     * @return Album[]
     */
    public function searchPublishedAlbums(
        string $query,
        int $limit = 25,
    ): array {
        return $this->createQueryBuilder('a')
            ->where('a.parent IS NULL')
            ->andWhere('a.published = TRUE')
            ->andWhere('a.startDateTime IS NOT NULL')
            ->andWhere('a.endDateTime IS NOT NULL')
            ->andWhere('LOWER(UNACCENT(a.name)) LIKE LOWER(UNACCENT(:query))')
            ->setParameter(
                'query',
                '%' . addcslashes(
                    $query,
                    '%_',
                ) . '%',
            )
            ->orderBy(
                'a.startDateTime',
                SortDirection::Descending,
            )
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    /**
     * The start date of every published, dated root album, in one query, so the overview can derive the association
     * years that actually have albums (a year with none never reaches the year switcher).
     *
     * @return list<array{startDateTime: DateTimeImmutable}>
     */
    public function getPublishedRootAlbumStartDates(): array
    {
        /** @var list<array{startDateTime: DateTimeImmutable}> $rows */
        $rows = $this->createQueryBuilder('a')
            ->select('a.startDateTime')
            ->where('a.parent IS NULL')
            ->andWhere('a.startDateTime IS NOT NULL')
            ->andWhere('a.published = TRUE')
            ->getQuery()
            ->getResult();

        return $rows;
    }

    /**
     * The number of direct sub-albums each of the given albums has, keyed by album id, in a single query, so a grid of
     * album cards does not issue one `COUNT(*) ... WHERE parent_id = ?` per card. Albums with no sub-albums are absent.
     * Public overviews pass `$publishedOnly` so a draft sub-album is not counted against a published parent.
     *
     * @param Album[] $albums
     *
     * @return array<int, int>
     */
    public function getSubAlbumCounts(
        array $albums,
        bool $publishedOnly = false,
    ): array {
        if ([] === $albums) {
            return [];
        }

        $qb = $this->createQueryBuilder('a')
            ->select(
                'IDENTITY(a.parent) AS parentId',
                'COUNT(a.id) AS total',
            )
            ->where('a.parent IN (:parents)')
            ->setParameter(
                'parents',
                $albums,
            )
            ->groupBy('a.parent');

        if ($publishedOnly) {
            $qb->andWhere('a.published = TRUE');
        }

        $counts = [];
        foreach ($qb->getQuery()->getScalarResult() as $row) {
            $counts[(int) $row['parentId']] = (int) $row['total'];
        }

        return $counts;
    }

    /**
     * All root (top-level) albums, most recent first, for the board admin overview. A hidden sort key keeps undated
     * albums last, where PostgreSQL's descending sort would put them first; both published and unpublished albums are
     * returned.
     *
     * @return Album[]
     */
    public function findRootAlbums(): array
    {
        return $this->createQueryBuilder('a')
            ->addSelect('CASE WHEN a.startDateTime IS NULL THEN 1 ELSE 0 END AS HIDDEN undated')
            ->where('a.parent IS NULL')
            ->orderBy(
                'undated',
                SortDirection::Ascending,
            )
            ->addOrderBy(
                'a.startDateTime',
                SortDirection::Descending,
            )
            ->getQuery()
            ->getResult();
    }

    /**
     * @return Paginator<Album>
     */
    public function paginatePublished(
        int $page,
        int $pageSize,
    ): Paginator {
        $qb = $this->createQueryBuilder('a')
            ->where('a.published = TRUE')
            ->orderBy(
                'a.startDateTime',
                SortDirection::Descending,
            )
            ->addOrderBy(
                'a.id',
                SortDirection::Descending,
            )
            ->setFirstResult(($page - 1) * $pageSize)
            ->setMaxResults($pageSize);

        return new Paginator(
            $qb->getQuery(),
            false,
        );
    }

    public function findPublished(int $id): ?Album
    {
        return $this->findOneBy(
            [
                'id' => $id,
                'published' => true,
            ],
        );
    }

    /**
     * The cards among `$albumIds` that have a published descendant created since `$since`, as card/descendant pairs.
     * The recursion visits published albums only, so a published album below a draft is never reached and cannot mark a
     * card. One query for a whole grid, where walking the ancestors of every recent album cost a query per ancestor.
     *
     * @param int[] $albumIds
     *
     * @return list<array{rootId: int, descendantId: int}>
     */
    public function findRecentPublishedDescendants(
        array $albumIds,
        DateTimeImmutable $since,
    ): array {
        if ([] === $albumIds) {
            return [];
        }

        $sql = <<<'QUERY'
            WITH RECURSIVE album_subtree (root_id, id, created_at) AS (
                SELECT id, id, createdat FROM Album WHERE id IN (:album_ids)
                UNION ALL
                SELECT s.root_id, a.id, a.createdat
                FROM Album a
                INNER JOIN album_subtree s ON a.parent_id = s.id
                WHERE a.published = TRUE
            )
            SELECT root_id AS "rootId", id AS "descendantId"
            FROM album_subtree
            WHERE id <> root_id
              AND created_at >= :since
            QUERY;

        $rows = $this->getEntityManager()->getConnection()->fetchAllAssociative(
            $sql,
            [
                'album_ids' => $albumIds,
                'since' => $since->format('Y-m-d H:i:s'),
            ],
            ['album_ids' => ArrayParameterType::INTEGER],
        );

        $pairs = [];
        foreach ($rows as $row) {
            $pairs[] = [
                'rootId' => intval($row['rootId']),
                'descendantId' => intval($row['descendantId']),
            ];
        }

        return $pairs;
    }

    /**
     * The published sub-albums of the given albums, so their count can pass the voter per sub-album rather than being
     * summed in SQL.
     *
     * @param Album[] $albums
     *
     * @return Album[]
     */
    public function findPublishedChildrenOf(array $albums): array
    {
        if ([] === $albums) {
            return [];
        }

        return $this->createQueryBuilder('a')
            ->where('a.parent IN (:parents)')
            ->andWhere('a.published = TRUE')
            ->setParameter(
                'parents',
                $albums,
            )
            ->getQuery()
            ->getResult();
    }

    /**
     * The published sub-albums of an album, oldest first, so a parent's parts are listed in the order they happened
     * (the same order the album's own photos are in).
     *
     * @return Album[]
     */
    public function findPublishedChildren(Album $album): array
    {
        return $this->createQueryBuilder('a')
            ->where('a.parent = :parent')
            ->andWhere('a.published = TRUE')
            ->setParameter(
                'parent',
                $album,
            )
            ->orderBy(
                'a.startDateTime',
                SortDirection::Ascending,
            )
            ->getQuery()
            ->getResult();
    }

    /**
     * The published albums linked directly to an activity, oldest first.
     *
     * @return Album[]
     */
    public function findPublishedByActivity(Activity $activity): array
    {
        return $this->createQueryBuilder('a')
            ->where('a.activity = :activity')
            ->andWhere('a.published = TRUE')
            ->setParameter(
                'activity',
                $activity,
            )
            ->orderBy(
                'a.startDateTime',
                SortDirection::Ascending,
            )
            ->getQuery()
            ->getResult();
    }
}
