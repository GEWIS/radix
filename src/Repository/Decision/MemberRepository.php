<?php

declare(strict_types=1);

namespace App\Repository\Decision;

use App\Entity\Database\Enums\MembershipTypes;
use App\Entity\Decision\Member;
use App\Entity\Decision\Organ;
use App\Entity\Decision\OrganMember;
use App\Entity\User\User;
use App\Entity\User\UserRole;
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
use function ctype_digit;
use function strtolower;
use function trim;

/**
 * @extends ServiceEntityRepository<Member>
 */
class MemberRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct(
            $registry,
            Member::class,
        );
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
     * Operates on Member (not User), so it also resolves Members projected from the ledger that do not yet have a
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
        string $orderColumn = 'generation',
        string $orderDirection = 'DESC',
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
            LEFT JOIN usersettings ON usersettings.lidnr = m.lidnr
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
                AND COALESCE(usersettings.photoTaggingOptOut, FALSE) = FALSE
            ORDER BY $orderColumn $orderDirection LIMIT :limit
            QUERY;

        $query = $this->getEntityManager()->createNativeQuery(
            $sql,
            $rsm,
        );
        $query->setParameter(
            ':name',
            '%' . strtolower($name) . '%',
        )
            ->setParameter(
                ':limit',
                $maxResults,
            );

        return $query->getArrayResult();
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

        $sql = <<<'QUERY'
            SELECT m.lidnr,
                CONCAT_WS(
                    ' ',
                    m.firstName,
                    CASE WHEN LENGTH(m.middleName) > 0 THEN m.middleName ELSE NULL END,
                    m.lastName
                ) AS "fullName",
                m.generation
            FROM member m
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
            ORDER BY m.generation DESC, m.lidnr ASC LIMIT :limit
            QUERY;

        $query = $this->getEntityManager()->createNativeQuery(
            $sql,
            $rsm,
        );
        $query->setParameter(
            ':name',
            '%' . strtolower($name) . '%',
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
     * We do not show members whose membership has expired or who are hidden.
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

        // unfortunately, there is no support for functions like DAY() and MONTH()
        // in doctrine2, thus we have to use the NativeSQL here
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
     * Find all organs of this member.
     *
     * @return Organ[]
     */
    public function findOrgans(Member $member): array
    {
        $qb = $this->getEntityManager()->createQueryBuilder();
        $qb->select('DISTINCT o')
            ->from(
                Organ::class,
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
     * @return OrganMember[]
     */
    public function findCurrentInstallations(Member $member): array
    {
        $qb = $this->getEntityManager()->createQueryBuilder();
        $qb->select('om')
            ->from(
                OrganMember::class,
                'om',
            )
            ->leftJoin(
                'om.organ',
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
     * @return OrganMember[]
     */
    public function findHistoricalInstallations(Member $member): array
    {
        $qb = $this->getEntityManager()->createQueryBuilder();
        $qb->select('om')
            ->from(
                OrganMember::class,
                'om',
            )
            ->leftJoin(
                'om.organ',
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
                OrganMember::class,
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
            $needle = '%' . strtolower($search) . '%';
            $expr = $qb->expr()->orX(
                $qb->expr()->like(
                    'LOWER(m.firstName)',
                    ':needle',
                ),
                $qb->expr()->like(
                    'LOWER(m.middleName)',
                    ':needle',
                ),
                $qb->expr()->like(
                    'LOWER(m.lastName)',
                    ':needle',
                ),
                $qb->expr()->like(
                    "LOWER(CONCAT(m.firstName, ' ', m.lastName))",
                    ':needle',
                ),
                $qb->expr()->like(
                    "LOWER(CONCAT(m.firstName, ' ', CONCAT(m.middleName, CONCAT(' ', m.lastName))))",
                    ':needle',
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
     * Fetch all members including their associated user.
     *
     * NOTE: The ordering of the return array is not as you might expect. The actual result will be like:
     *
     * array{
     *     0: Member,
     *     1: ?UserModel,
     *     2: Member,
     *     3: ... (repeat pattern)
     * }
     *
     * In other words, every 2 rows represent a single `Member`.
     *
     * @return array<array-key, Member|User|UserRole|null>
     */
    public function findAllWithUserDetails(): array
    {
        $qb = $this->createQueryBuilder('m');
        // `u.settings` is fetch-joined because `User::$settings` is an eager inverse one-to-one; without it, hydrating
        // each user here would fire one extra query per user.
        $qb->leftJoin(
            User::class,
            'u',
            'ON',
            'm.lidnr = u.lidnr',
        )
            ->addSelect('u')
            ->leftJoin(
                'u.settings',
                's',
            )
            ->addSelect('s');

        return $qb->getQuery()->getResult();
    }

    /**
     * Loads the organ and board installations of the given members, so that {@see Member::isActive()} and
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

        foreach (['organInstallations', 'boardInstallations'] as $association) {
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
