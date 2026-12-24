<?php

declare(strict_types=1);

namespace App\Repository\Association;

use App\Entity\Association\Body;
use App\Entity\Association\SubDecision\Foundation;
use App\Entity\Register\Enums\BodyTypes;
use DateTimeImmutable;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\NonUniqueResultException;
use Doctrine\ORM\QueryBuilder;
use Doctrine\ORM\Tools\Pagination\Paginator;
use Doctrine\Persistence\ManagerRegistry;
use SortDirection;

use function array_map;
use function mb_strtolower;
use function preg_match;
use function trim;

/**
 * @extends ServiceEntityRepository<Body>
 */
class BodyRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct(
            $registry,
            Body::class,
        );
    }

    /**
     * Find all active bodies.
     *
     * @return Body[]
     */
    public function findActive(?BodyTypes $type = null): array
    {
        // `bodyInformation` is an inverse-side one-to-one, which Doctrine cannot proxy: without the join every
        // body costs a SELECT of its own, whether or not the caller looks at the page.
        $qb = $this->createQueryBuilder('o')
            ->leftJoin(
                'o.bodyInformation',
                'oi',
            )
            ->addSelect('oi');
        $this->applyNotAbrogated($qb);

        if (null !== $type) {
            $qb->andWhere('o.type = :type')
                ->setParameter(
                    'type',
                    $type,
                );
        }

        return $qb->getQuery()->getResult();
    }

    /**
     * @param list<int>|null $bodyIds when given, only these bodies are listed; an empty list
     *                              lists nothing
     *
     * @return Paginator<Body>
     */
    public function paginateBodies(
        ?BodyTypes $type,
        bool $includeAbrogated,
        int $page,
        int $pageSize,
        string $search = '',
        ?array $bodyIds = null,
    ): Paginator {
        // `bodyInformation` is an inverse-side one-to-one, which Doctrine cannot proxy: without the join the
        // listing costs one SELECT per row on the page.
        $qb = $this->createQueryBuilder('o')
            ->leftJoin(
                'o.bodyInformation',
                'oi',
            )
            ->addSelect('oi');

        if (!$includeAbrogated) {
            $this->applyNotAbrogated($qb);
        }

        if (null !== $type) {
            $qb->andWhere('o.type = :type')
                ->setParameter(
                    'type',
                    $type,
                );
        }

        if (null !== $bodyIds) {
            if ([] === $bodyIds) {
                $qb->andWhere('1 = 0');
            } else {
                $qb->andWhere('o.id IN (:bodyIds)')
                    ->setParameter(
                        'bodyIds',
                        $bodyIds,
                    );
            }
        }

        $this->applySearch(
            $qb,
            $search,
        );

        $qb->orderBy(
            'o.abbr',
            SortDirection::Ascending,
        )
            ->addOrderBy(
                'o.id',
                SortDirection::Ascending,
            )
            ->setFirstResult(($page - 1) * $pageSize)
            ->setMaxResults($pageSize);

        return new Paginator(
            $qb->getQuery(),
            false,
        );
    }

    /**
     * The ids of the bodies of one kind that an overview lists, in alphabetical order. Ids rather than entities so the
     * overview can shuffle or page them before hydrating only the ones it shows. When labels are given, only the
     * bodies whose live revision carries one of them, because that is the revision the overviews show on the card.
     *
     * @param int[] $labelIds
     *
     * @return int[]
     */
    public function findOverviewIds(
        BodyTypes $type,
        bool $abrogated,
        string $search = '',
        array $labelIds = [],
    ): array {
        $qb = $this->createQueryBuilder('o')
            ->select('o.id')
            ->where('o.type = :type')
            ->setParameter(
                'type',
                $type,
            )
            ->orderBy(
                'o.abbr',
                SortDirection::Ascending,
            );

        if ($abrogated) {
            $this->applyAbrogated($qb);
        } else {
            $this->applyNotAbrogated($qb);
        }

        $this->applySearch(
            $qb,
            $search,
        );

        // A subquery rather than a join, because a body with two of the labels would come back twice and the ids
        // feed both the count and the ordered list.
        if ([] !== $labelIds) {
            $withLabels = $this->createQueryBuilder('f')
                ->select('f.id')
                ->join(
                    'f.bodyInformation',
                    'fi',
                )
                ->join(
                    'fi.liveRevision',
                    'flr',
                )
                ->join(
                    'flr.labels',
                    'flb',
                )
                ->where('flb.id IN (:labelIds)');

            // The subquery's parameters stay on its own builder, and the DQL is embedded as text, so the binding has
            // to be made on the outer query or the placeholder goes unbound.
            $qb->andWhere($qb->expr()->in('o.id', $withLabels->getDQL()))
                ->setParameter(
                    'labelIds',
                    $labelIds,
                );
        }

        return array_map(
            static fn (array $row): int => (int) $row['id'],
            $qb->getQuery()->getScalarResult(),
        );
    }

    /**
     * Hydrate the given bodies, in the order they are requested, with the page each one is shown by. The labels are
     * fetched with it: the card draws a badge per label, which is two lazy loads per card (the collection, then a
     * name row per label) without the fetch. Ids that no longer resolve to a body are left out.
     *
     * @param int[] $ids
     *
     * @return Body[]
     */
    public function findOverviewByIds(array $ids): array
    {
        if ([] === $ids) {
            return [];
        }

        $bodies = $this->createQueryBuilder(
            'o',
            'o.id',
        )
            ->addSelect(
                'i',
                'lr',
                'sd',
                'sl',
                'lbl',
                'lbln',
            )
            ->leftJoin(
                'o.bodyInformation',
                'i',
            )
            ->leftJoin(
                'i.liveRevision',
                'lr',
            )
            ->leftJoin(
                'lr.shortDescription',
                'sd',
            )
            ->leftJoin(
                'lr.socialLinks',
                'sl',
            )
            ->leftJoin(
                'lr.labels',
                'lbl',
            )
            ->leftJoin(
                'lbl.name',
                'lbln',
            )
            ->where('o.id IN (:ids)')
            ->setParameter(
                'ids',
                $ids,
            )
            ->getQuery()
            ->getResult();

        $ordered = [];
        foreach ($ids as $id) {
            if (!isset($bodies[$id])) {
                continue;
            }

            $ordered[] = $bodies[$id];
        }

        return $ordered;
    }

    /**
     * Every body that has gone by this abbreviation, newest first. An abbreviation is reused: a committee is
     * abrogated and years later another one is founded under the same letters, and both have a page of their own.
     *
     * @return Body[]
     */
    public function findAllByAbbr(
        string $abbr,
        ?BodyTypes $type = null,
    ): array {
        $qb = $this->createQueryBuilder('o')
            ->where('o.abbr = :abbr')
            ->setParameter(
                'abbr',
                $abbr,
            )
            ->orderBy(
                'o.foundationDate',
                SortDirection::Descending,
            );

        if (null !== $type) {
            $qb->andWhere('o.type = :type')
                ->setParameter(
                    'type',
                    $type,
                );
        }

        return $qb->getQuery()->getResult();
    }

    /**
     * Eagerly loads what the administrative overview reads from each body: its page, the revision being worked on, the
     * one before that and the one visitors see. Without this every row lazy-loads four associations of its own, which
     * for the board, who sees every body there is, runs into the hundreds of queries.
     *
     * The result is discarded; hydrating it fills the associations on the bodies that were passed in.
     *
     * @param Body[] $bodies
     */
    public function warmPageAssociations(array $bodies): void
    {
        if ([] === $bodies) {
            return;
        }

        $this->createQueryBuilder('o')
            ->addSelect(
                'i',
                'current',
                'previous',
                'live',
            )
            ->leftJoin(
                'o.bodyInformation',
                'i',
            )
            ->leftJoin(
                'i.currentRevision',
                'current',
            )
            ->leftJoin(
                'current.previousRevision',
                'previous',
            )
            ->leftJoin(
                'i.liveRevision',
                'live',
            )
            ->where('o IN (:bodies)')
            ->setParameter(
                'bodies',
                $bodies,
            )
            ->getQuery()
            ->getResult();
    }

    /**
     * Check if a body with id `$id` is not abrogated.
     */
    public function findActiveById(int $id): ?Body
    {
        $qb = $this->createQueryBuilder('o');
        $qb->where('o.id = :id');
        $this->applyNotAbrogated($qb);

        $qb->setParameter(
            'id',
            $id,
        );

        return $qb->getQuery()->getOneOrNullResult();
    }

    /**
     * Find all abrogated bodies.
     *
     * @return Body[]
     */
    public function findAbrogated(?BodyTypes $type = null): array
    {
        // `bodyInformation` is an inverse-side one-to-one, which Doctrine cannot proxy: without the join every
        // body costs a SELECT of its own, whether or not the caller looks at the page.
        $qb = $this->createQueryBuilder('o')
            ->leftJoin(
                'o.bodyInformation',
                'oi',
            )
            ->addSelect('oi');
        $this->applyAbrogated($qb);
        $qb->orderBy(
            'o.abrogationDate',
            SortDirection::Descending,
        );

        if (null !== $type) {
            $qb->andWhere('o.type = :type')
                ->setParameter(
                    'type',
                    $type,
                );
        }

        return $qb->getQuery()->getResult();
    }

    /**
     * Find a body with all information.
     *
     * @throws NonUniqueResultException
     */
    public function findBody(int $id): ?Body
    {
        $qb = $this->createQueryBuilder('o');
        $qb->addSelect('om, m')
            ->leftJoin(
                'o.members',
                'om',
            )
            ->leftJoin(
                'om.member',
                'm',
            )
            ->where('o.id = :id');

        $qb->setParameter(
            'id',
            $id,
        );

        return $qb->getQuery()->getOneOrNullResult();
    }

    /**
     * The bodies that are not abrogated: no abrogation date, or one still in the future. The `:now` parameter is
     * bound here.
     */
    private function applyNotAbrogated(QueryBuilder $qb): QueryBuilder
    {
        return $qb->andWhere($qb->expr()->orX(
            $qb->expr()->isNull('o.abrogationDate'),
            $qb->expr()->gt(
                'o.abrogationDate',
                ':now',
            ),
        ))
            ->setParameter(
                'now',
                new DateTimeImmutable(),
                Types::DATETIME_IMMUTABLE,
            );
    }

    /**
     * The bodies that are abrogated: an abrogation date at or before now. The `:now` parameter is bound here.
     */
    private function applyAbrogated(QueryBuilder $qb): QueryBuilder
    {
        return $qb->andWhere($qb->expr()->andX(
            $qb->expr()->isNotNull('o.abrogationDate'),
            $qb->expr()->lte(
                'o.abrogationDate',
                ':now',
            ),
        ))
            ->setParameter(
                'now',
                new DateTimeImmutable(),
                Types::DATETIME_IMMUTABLE,
            );
    }

    /**
     * Applies the accent-insensitive abbreviation and name search shared by the body overviews.
     */
    private function applySearch(
        QueryBuilder $qb,
        string $search,
    ): void {
        $search = trim($search);
        if ('' === $search) {
            return;
        }

        $qb->andWhere($qb->expr()->orX(
            'LOWER(UNACCENT(o.abbr)) LIKE LOWER(UNACCENT(:search))',
            'LOWER(UNACCENT(o.name)) LIKE LOWER(UNACCENT(:search))',
        ))
            ->setParameter(
                'search',
                '%' . mb_strtolower($search) . '%',
            );
    }

    /**
     * Every active body the SCIM sync page can push, in alphabetical order. The foundation is
     * joined so a row needs no per-body lookup for the hash the select submits.
     *
     * @return list<Body>
     */
    public function findAllForSyncSelect(): array
    {
        $qb = $this->createQueryBuilder('o')
            ->join(
                'o.foundation',
                'f',
            )
            ->addSelect('f')
            ->orderBy(
                'o.abbr',
                SortDirection::Ascending,
            )
            ->addOrderBy(
                'o.id',
                SortDirection::Ascending,
            );
        $this->applyNotAbrogated($qb);

        return $qb->getQuery()->getResult();
    }

    /**
     * Every active body's id mapped to its foundation hash, in one query for the member sync's
     * group refs.
     *
     * @return array<int, string>
     */
    public function findFoundationHashes(): array
    {
        $qb = $this->createQueryBuilder('o')
            ->select(
                'o.id AS id',
                'f.meeting_type AS meetingType',
                'f.meeting_number AS meetingNumber',
                'f.decision_point AS decisionPoint',
                'f.decision_number AS decisionNumber',
                'f.sequence AS sequence',
            )
            ->join(
                'o.foundation',
                'f',
            );
        $this->applyNotAbrogated($qb);
        $rows = $qb->getQuery()->getScalarResult();

        $hashes = [];
        foreach ($rows as $row) {
            $hashes[(int) $row['id']] = Foundation::hashFor(
                (string) $row['meetingType'],
                (int) $row['meetingNumber'],
                (int) $row['decisionPoint'],
                (int) $row['decisionNumber'],
                (int) $row['sequence'],
            );
        }

        return $hashes;
    }

    /**
     * The body a foundation hash names. The hash is the projection foundation's own identity
     * (`SubDecision\Foundation::getHash()`: `{meetingType}-{number}.{point}.{number}.{sequence}`),
     * so it is stable across the nightly projection rebuild and survives a later body reusing the
     * abbreviation. The foundation is a composite primary key, which DQL cannot compare as an
     * association; the components are compared individually instead.
     */
    public function findByFoundationHash(string $hash): ?Body
    {
        if (
            1 !== preg_match(
                '/^([A-Za-z]+)-(\d+)\.(\d+)\.(\d+)\.(\d+)$/',
                $hash,
                $matches,
            )
        ) {
            return null;
        }

        return $this->createQueryBuilder('o')
            ->join(
                'o.foundation',
                'f',
            )
            ->where('f.meeting_type = :meetingType')
            ->andWhere('f.meeting_number = :meetingNumber')
            ->andWhere('f.decision_point = :decisionPoint')
            ->andWhere('f.decision_number = :decisionNumber')
            ->andWhere('f.sequence = :sequence')
            ->setParameter(
                'meetingType',
                $matches[1],
            )
            ->setParameter(
                'meetingNumber',
                (int) $matches[2],
            )
            ->setParameter(
                'decisionPoint',
                (int) $matches[3],
            )
            ->setParameter(
                'decisionNumber',
                (int) $matches[4],
            )
            ->setParameter(
                'sequence',
                (int) $matches[5],
            )
            ->getQuery()
            ->getOneOrNullResult();
    }
}
