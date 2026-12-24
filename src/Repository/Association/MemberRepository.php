<?php

declare(strict_types=1);

namespace App\Repository\Association;

use App\Entity\Association\Body;
use App\Entity\Association\BodyMember;
use App\Entity\Association\Member;
use App\Entity\Register\Enums\MembershipTypes;
use App\Entity\User\User;
use DateTimeImmutable;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Query\Expr\Join;
use Doctrine\ORM\Query\ResultSetMapping;
use Doctrine\ORM\Query\ResultSetMappingBuilder;
use Doctrine\ORM\Tools\Pagination\Paginator;
use Doctrine\Persistence\ManagerRegistry;
use SortDirection;

use function array_map;
use function array_values;
use function ctype_digit;
use function mb_strtolower;
use function strtolower;
use function trim;

/**
 * @extends ServiceEntityRepository<Member>
 */
class MemberRepository extends ServiceEntityRepository
{
    use ActiveMemberTrait;

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct(
            $registry,
            Member::class,
        );
    }

    /**
     * The lidnrs of the active members of one type. Active means the membership has not expired,
     * the account is not hidden and not deleted, so a lapsed graduate drops out of the graduate
     * like any other lapsed membership. `$type` null selects every active member.
     *
     * @return list<int>
     */
    public function findActiveLidnrsByType(?MembershipTypes $type): array
    {
        $qb = $this->createQueryBuilder('m')
            ->select('m.lidnr')
            ->where($this->activeMemberDql('m'));

        if (null !== $type) {
            $qb->andWhere('m.type = :type')
                ->setParameter(
                    'type',
                    $type,
                );
        }

        return array_values(array_map(
            static fn (array $row): int => (int) $row['lidnr'],
            $qb->getQuery()->getScalarResult(),
        ));
    }

    /**
     * The subset of the given lidnrs whose members are active: not deleted, not hidden and not
     * expired. The custom groups push this subset, so a member who is no longer active in the
     * register leaves the groups it is stored in.
     *
     * @param list<int> $lidnrs
     *
     * @return list<int>
     */
    public function findActiveLidnrs(array $lidnrs): array
    {
        if ([] === $lidnrs) {
            return [];
        }

        $rows = $this->createQueryBuilder('m')
            ->select('m.lidnr')
            ->where('m.lidnr IN (:lidnrs)')
            ->andWhere($this->activeMemberDql('m'))
            ->setParameter(
                'lidnrs',
                array_values($lidnrs),
            )
            ->getQuery()
            ->getScalarResult();

        return array_values(array_map(
            static fn (array $row): int => (int) $row['lidnr'],
            $rows,
        ));
    }

    /**
     * The non-deleted members with a SCIM account whose expiration passed after their last push.
     * The scheduled expiry sync uses this to push the transition without sweeping every member.
     * The condition compares the expiration date with the last push rather than selecting a single
     * day, so a run after downtime catches every expiry missed since the last successful push.
     *
     * @return list<Member>
     */
    public function findExpiredSinceLastSync(): array
    {
        return $this->createQueryBuilder('m')
            ->where('m.deleted = false')
            ->andWhere('m.scimId IS NOT NULL')
            ->andWhere('m.expiration < :now')
            ->andWhere('m.scimSyncedAt IS NULL OR m.scimSyncedAt < m.expiration')
            ->setParameter(
                'now',
                new DateTimeImmutable(),
            )
            ->getQuery()
            ->getResult();
    }

    /**
     * Every member's SCIM id, in one query, for a group sweep that resolves many overlapping
     * memberships. Loading this map once avoids re-querying and parameterizing thousands of
     * ids for every status or body group.
     *
     * @return array<int, string> lidnr to SCIM id
     */
    public function findAllScimIds(): array
    {
        $rows = $this->createQueryBuilder('m')
            ->select(
                'm.lidnr AS lidnr',
                'm.scimId AS scimId',
            )
            ->where('m.scimId IS NOT NULL')
            ->getQuery()
            ->getScalarResult();

        $ids = [];
        foreach ($rows as $row) {
            $ids[(int) $row['lidnr']] = (string) $row['scimId'];
        }

        return $ids;
    }

    /**
     * The SCIM ids of the given members that have one. A group's membership is only resolvable
     * once every member has an id; the caller dispatches the user syncs of the missing members,
     * and the group is synced again once they have ids.
     *
     * @param list<int> $lidnrs
     *
     * @return array<int, string> lidnr to SCIM id
     */
    public function findScimIds(array $lidnrs): array
    {
        if ([] === $lidnrs) {
            return [];
        }

        $rows = $this->createQueryBuilder('m')
            ->select(
                'm.lidnr AS lidnr',
                'm.scimId AS scimId',
            )
            ->where('m.scimId IS NOT NULL')
            ->andWhere('m.lidnr IN (:lidnrs)')
            ->setParameter(
                'lidnrs',
                array_values($lidnrs),
            )
            ->getQuery()
            ->getScalarResult();

        $ids = [];
        foreach ($rows as $row) {
            $ids[(int) $row['lidnr']] = (string) $row['scimId'];
        }

        return $ids;
    }

    /**
     * The number of projected members, excluding deleted members.
     */
    public function countAllMembers(): int
    {
        return (int) $this->createQueryBuilder('m')
            ->select('COUNT(m.lidnr)')
            ->where('m.deleted = :false')
            ->setParameter(
                'false',
                false,
            )
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * The members with a recorded SCIM id and a completed push, excluding deleted members.
     */
    public function countSynced(): int
    {
        return (int) $this->createQueryBuilder('m')
            ->select('COUNT(m.lidnr)')
            ->where('m.scimId IS NOT NULL')
            ->andWhere('m.scimSyncedAt IS NOT NULL')
            ->andWhere('m.deleted = :false')
            ->setParameter(
                'false',
                false,
            )
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * The timestamp of the newest successful member push, or null when no member ever synced.
     */
    public function maxScimSyncedAt(): ?DateTimeImmutable
    {
        $row = $this->createQueryBuilder('m')
            ->select('MAX(m.scimSyncedAt) AS lastSyncedAt')
            ->getQuery()
            ->getSingleResult();

        // An aggregate loses the column's type mapping and comes back as a string.
        if (null === $row['lastSyncedAt']) {
            return null;
        }

        return new DateTimeImmutable($row['lastSyncedAt']);
    }

    /**
     * Find a member by its membership number (NOTE: only members who are not deleted are returned).
     *
     * @param int $number Membership number
     */
    public function findByLidnr(int $number): ?Member
    {
        return $this->findOneBy([
            'lidnr' => $number,
            'deleted' => false,
        ]);
    }

    /**
     * Find a member (by lidnr).
     *
     * Do not calculate memberships.
     */
    public function findSimple(int $lidnr): ?Member
    {
        $qb = $this->createQueryBuilder('m');
        $qb->where('m.lidnr = :lidnr')
            ->orderBy(
                'm.lidnr',
                SortDirection::Descending,
            );

        $qb->setParameter(
            ':lidnr',
            $lidnr,
        );

        return $qb->getQuery()->getOneOrNullResult();
    }

    /**
     * Used for password resets to look up a member by email + lidnr; does not include members who are hidden, expired,
     * and/or deleted. These requirements are also used during the login process.
     *
     * Operates on Member (not User), so it also resolves Members projected from the register that do not yet have a
     * User row.
     */
    public function findForReset(
        string $email,
        int $lidnr,
    ): ?Member {
        $qb = $this->createQueryBuilder('m')
            ->where('m.lidnr = :lidnr')
            ->andWhere('LOWER(m.email) = :email')
            ->andWhere('m.deleted = :false')
            ->andWhere('m.hidden = :false')
            ->andWhere('m.expiration > :now');

        $qb->setParameter(
            'lidnr',
            $lidnr,
        )
            ->setParameter(
                'email',
                strtolower($email),
            )
            ->setParameter(
                'false',
                false,
            )
            ->setParameter(
                'now',
                new DateTimeImmutable('now'),
                Types::DATETIME_IMMUTABLE,
            );

        return $qb->getQuery()->getOneOrNullResult();
    }

    /**
     * Finds members (lidnr, full name, and generation) by (part of) their name.
     *
     * @param string $name (part of) the full name of a member
     *
     * @return array<array-key, array{
     *     lidnr: int,
     *     fullName: string,
     *     generation: int,
     * }>
     */
    public function searchByName(
        string $name,
        int $maxResults = 32,
    ): array {
        return $this->findByName(
            $name,
            $maxResults,
            'LEFT JOIN usersettings ON usersettings.lidnr = m.lidnr',
            'AND COALESCE(usersettings.photoTaggingOptOut, FALSE) = FALSE',
            'generation DESC',
        );
    }

    /**
     * Finds members by (part of) their name for the member directory. Unlike {@see searchByName} this does not
     * exclude members who opted out of photo tagging; that preference is about tagging, not about being findable.
     *
     * @return array<array-key, array{
     *     lidnr: int,
     *     fullName: string,
     *     generation: int,
     * }>
     */
    public function searchDirectory(
        string $name,
        int $maxResults = 32,
    ): array {
        return $this->findByName(
            $name,
            $maxResults,
            '',
            '',
            'm.generation DESC, m.lidnr ASC',
        );
    }

    /**
     * The shared body of the two name searches: the name predicate, the visibility filters and the result shape. The
     * two searches differ in the join they need, the extra filter and the order, which are passed in as fragments;
     * that is why the SQL is assembled by interpolation rather than as a nowdoc.
     *
     * @param string $join        the join lines, or an empty string for none
     * @param string $extraFilter the extra WHERE lines, or an empty string for none
     * @param string $orderBy     the ORDER BY clause
     *
     * @return array<array-key, array{
     *     lidnr: int,
     *     fullName: string,
     *     generation: int,
     * }>
     */
    private function findByName(
        string $name,
        int $maxResults,
        string $join,
        string $extraFilter,
        string $orderBy,
    ): array {
        $rsm = new ResultSetMapping();
        $rsm->addScalarResult(
            'lidnr',
            'lidnr',
            'integer',
        )
            ->addScalarResult(
                'fullName',
                'fullName',
            )
            ->addScalarResult(
                'generation',
                'generation',
                'integer',
            );

        $sql = <<<QUERY
            SELECT m.lidnr,
                CONCAT_WS(
                    ' ',
                    m.firstName,
                    CASE WHEN LENGTH(m.middleName) > 0 THEN m.middleName ELSE NULL END,
                    m.lastName
                ) AS "fullName",
                m.generation
            FROM member m
            {$join}
            WHERE
                (
                CONCAT(LOWER(unaccent(m.firstName)), ' ', LOWER(unaccent(m.lastName))) LIKE unaccent(:name)
                OR CONCAT(
                    LOWER(unaccent(m.firstName)),
                    ' ',
                    LOWER(unaccent(m.middleName)),
                    ' ',
                    LOWER(unaccent(m.lastName))
                ) LIKE unaccent(:name)
                )
                AND m.deleted = FALSE
                AND m.expiration >= CURRENT_DATE
                AND m.hidden = FALSE
                {$extraFilter}
            ORDER BY {$orderBy} LIMIT :limit
            QUERY;

        $query = $this->getEntityManager()->createNativeQuery(
            $sql,
            $rsm,
        );
        $query->setParameter(
            ':name',
            '%' . mb_strtolower($name) . '%',
        )
            ->setParameter(
                ':limit',
                $maxResults,
            );

        return $query->getArrayResult();
    }

    /**
     * Find all members whose birthday is today.
     *
     * Excludes members whose membership has expired or who are hidden.
     *
     * @return Member[]
     */
    public function findBirthdayMembers(): array
    {
        $today = new DateTimeImmutable('today');
        $month = (int) $today->format('n');
        $day = (int) $today->format('j');
        $isLeapYear = (bool) $today->format('L');

        // A February 29 birthday is observed on March 1 in a year that has no February 29.
        $observeLeapDay = !$isLeapYear && 3 === $month && 1 === $day;

        // Doctrine has no DAY() or MONTH() functions, so the query is written in native SQL
        $builder = new ResultSetMappingBuilder($this->getEntityManager());
        $builder->addRootEntityFromClassMetadata(
            $this->getEntityName(),
            'm',
        );

        $select = $builder->generateSelectClause(['m' => 't1']);

        $sql = <<<QUERY
            SELECT $select FROM member AS t1
            LEFT JOIN usersettings AS us ON us.lidnr = t1.lidnr
            WHERE (
                (
                    EXTRACT(MONTH FROM t1.birth) = :month
                    AND EXTRACT(DAY FROM t1.birth) = :day
                )
                OR (
                    :observeLeapDay
                    AND EXTRACT(MONTH FROM t1.birth) = 2
                    AND EXTRACT(DAY FROM t1.birth) = 29
                )
            )
            AND t1.deleted = FALSE
            AND t1.expiration > CURRENT_DATE
            AND t1.hidden = FALSE
            AND COALESCE(us.hideBirthdayOnFrontpage, FALSE) = FALSE
            ORDER BY t1.lidnr ASC
            QUERY;

        $query = $this->getEntityManager()->createNativeQuery(
            $sql,
            $builder,
        );
        $query->setParameter(
            'month',
            $month,
        );
        $query->setParameter(
            'day',
            $day,
        );
        $query->setParameter(
            'observeLeapDay',
            $observeLeapDay,
            Types::BOOLEAN,
        );

        return $query->getResult();
    }

    /**
     * Find all bodies of this member.
     *
     * @return Body[]
     */
    public function findBodies(Member $member): array
    {
        $qb = $this->getEntityManager()->createQueryBuilder();
        $qb->select('DISTINCT o')
            ->from(
                Body::class,
                'o',
            )
            ->join(
                'o.members',
                'om',
            )
            ->join(
                'om.member',
                'm',
            )
            ->where('m.lidnr = :lidnr')
            ->andWhere($qb->expr()->orX(
                $qb->expr()->isNull('om.dischargeDate'),
                $qb->expr()->gt(
                    'om.dischargeDate',
                    ':now',
                ),
            ));

        $qb->setParameter(
            'lidnr',
            $member->lidnr,
        )
            ->setParameter(
                'now',
                new DateTimeImmutable(),
                Types::DATETIME_IMMUTABLE,
            );

        return $qb->getQuery()->getResult();
    }

    /**
     * Find all active installations of a member.
     *
     * @return BodyMember[]
     */
    public function findCurrentInstallations(Member $member): array
    {
        $qb = $this->getEntityManager()->createQueryBuilder();
        $qb->select('om')
            ->from(
                BodyMember::class,
                'om',
            )
            ->leftJoin(
                'om.body',
                'o',
            )
            ->where('om.member = :member')
            ->andWhere('om.installDate <= :now')
            ->andWhere($qb->expr()->orX(
                $qb->expr()->isNull('om.dischargeDate'),
                $qb->expr()->gt(
                    'om.dischargeDate',
                    ':now',
                ),
            ));

        $qb->setParameter(
            'member',
            $member->lidnr,
        )
            ->setParameter(
                'now',
                new DateTimeImmutable(),
                Types::DATETIME_IMMUTABLE,
            );

        return $qb->getQuery()->getResult();
    }

    /**
     * Find all past installations of a member.
     *
     * @return BodyMember[]
     */
    public function findHistoricalInstallations(Member $member): array
    {
        $qb = $this->getEntityManager()->createQueryBuilder();
        $qb->select('om')
            ->from(
                BodyMember::class,
                'om',
            )
            ->leftJoin(
                'om.body',
                'o',
            )
            ->where('om.member = :member')
            ->andWhere($qb->expr()->andX(
                $qb->expr()->isNotNull('om.dischargeDate'),
                $qb->expr()->lte(
                    'om.dischargeDate',
                    ':now',
                ),
            ));

        $qb->setParameter(
            'member',
            $member->lidnr,
        )
            ->setParameter(
                'now',
                new DateTimeImmutable(),
                Types::DATETIME_IMMUTABLE,
            );

        return $qb->getQuery()->getResult();
    }

    /**
     * @return Paginator<Member>
     */
    public function paginateNormal(
        int $page,
        int $pageSize,
    ): Paginator {
        $qb = $this->createQueryBuilder('m');

        $qb->where('m.expiration >= CURRENT_TIMESTAMP()')
            ->andWhere('m.hidden = false')
            ->andWhere('m.deleted = false')
            ->orderBy(
                'm.lidnr',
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
     * @return Paginator<Member>
     */
    public function paginateActive(
        bool $includeInactiveFraternity,
        bool $includeDeleted,
        int $page,
        int $pageSize,
    ): Paginator {
        $qb = $this->createQueryBuilder('m');
        $qb->distinct()
            ->leftJoin(
                BodyMember::class,
                'om',
                Join::ON,
                'm.lidnr = om.member',
            )
            ->where('om.dischargeDate IS NULL OR om.dischargeDate > CURRENT_DATE()')
            ->andWhere('om.installDate <= CURRENT_DATE()')
            ->andWhere('om.function <> \'\'');

        if (!$includeInactiveFraternity) {
            $qb->andWhere('om.function <> \'Inactief Lid\'');
        }

        if (!$includeDeleted) {
            $qb->andWhere('m.deleted = false');
        }

        $qb->orderBy(
            'm.lidnr',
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
     * Admin overview paginator: every member, including hidden / deleted / expired ones, with their associated `User`
     * (if any) hydrated so the row can show whether the account is activated and whether MFA is enabled.
     *
     * @param array<string, mixed> $filters
     * @phpstan-param array{
     *     type?: MembershipTypes|null,
     *     hiddenOnly?: bool,
     *     deletedOnly?: bool,
     *     expiredOnly?: bool,
     *     activatedOnly?: bool,
     *     mfaOnly?: bool,
     * } $filters
     *
     * @return Paginator<Member>
     */
    public function paginateForAdmin(
        string $search,
        string $sort,
        string $direction,
        array $filters,
        int $page,
        int $pageSize,
    ): Paginator {
        $qb = $this->createQueryBuilder('m')
            ->leftJoin(
                User::class,
                'u',
                'ON',
                'm.lidnr = u.lidnr',
            );

        $search = trim($search);
        if ('' !== $search) {
            // The needle folds through the same LOWER(UNACCENT(...)) as the columns, so a search without accents
            // finds a name with them, as it does on the register's own member search.
            $needle = '%' . mb_strtolower($search) . '%';
            $expr = $qb->expr()->orX(
                $qb->expr()->like(
                    'LOWER(UNACCENT(m.firstName))',
                    'LOWER(UNACCENT(:needle))',
                ),
                $qb->expr()->like(
                    'LOWER(UNACCENT(m.middleName))',
                    'LOWER(UNACCENT(:needle))',
                ),
                $qb->expr()->like(
                    'LOWER(UNACCENT(m.lastName))',
                    'LOWER(UNACCENT(:needle))',
                ),
                $qb->expr()->like(
                    "LOWER(UNACCENT(CONCAT(m.firstName, ' ', m.lastName)))",
                    'LOWER(UNACCENT(:needle))',
                ),
                $qb->expr()->like(
                    "LOWER(UNACCENT(CONCAT(m.firstName, ' ', CONCAT(m.middleName, CONCAT(' ', m.lastName)))))",
                    'LOWER(UNACCENT(:needle))',
                ),
            );

            if (ctype_digit($search)) {
                $expr->add(
                    $qb->expr()->like(
                        'm.lidnr',
                        ':needle',
                    ),
                );
            }

            $qb->andWhere($expr)->setParameter(
                'needle',
                $needle,
            );
        }

        $typeFilter = $filters['type'] ?? null;
        if ($typeFilter instanceof MembershipTypes) {
            $qb->andWhere('m.type = :type')->setParameter(
                'type',
                $typeFilter->value,
                Types::STRING,
            );
        }

        if (true === ($filters['hiddenOnly'] ?? false)) {
            $qb->andWhere('m.hidden = true');
        }

        if (true === ($filters['deletedOnly'] ?? false)) {
            $qb->andWhere('m.deleted = true');
        }

        if (true === ($filters['expiredOnly'] ?? false)) {
            $qb->andWhere('m.expiration < :now')->setParameter(
                'now',
                new DateTimeImmutable(),
                Types::DATETIME_IMMUTABLE,
            );
        }

        if (true === ($filters['activatedOnly'] ?? false)) {
            $qb->andWhere('u.lidnr IS NOT NULL');
        }

        if (true === ($filters['mfaOnly'] ?? false)) {
            $qb->andWhere('u.totpSecret IS NOT NULL');
        }

        $orderField = match ($sort) {
            'name' => 'm.lastName',
            'type' => 'm.type',
            'expiration' => 'm.expiration',
            default => 'm.lidnr',
        };
        $qb->orderBy(
            $orderField,
            'desc' === strtolower($direction) ? SortDirection::Descending : SortDirection::Ascending,
        );

        $qb->setFirstResult(($page - 1) * $pageSize)->setMaxResults($pageSize);

        return new Paginator($qb);
    }

    /**
     * Loads the body and board installations of the given members, so that {@see Member::isActive()} and
     * {@see Member::isBoardMember()} do not each trigger a lazy load per member.
     *
     * Two queries rather than one: both associations are to-many, and joining them together multiplies the rows by
     * each other. The results are discarded; hydrating them populates the collections on the managed members.
     *
     * @param Member[] $members
     */
    public function warmInstallations(array $members): void
    {
        if ([] === $members) {
            return;
        }

        $lidnrs = array_map(
            static fn (Member $member): int => $member->lidnr,
            $members,
        );

        foreach (['bodyInstallations', 'boardInstallations'] as $association) {
            $this->createQueryBuilder('m')
                ->addSelect('i')
                ->leftJoin(
                    'm.' . $association,
                    'i',
                )
                ->where('m.lidnr IN (:lidnrs)')
                ->setParameter(
                    'lidnrs',
                    $lidnrs,
                )
                ->getQuery()
                ->getResult();
        }
    }
}
