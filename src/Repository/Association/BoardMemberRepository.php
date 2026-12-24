<?php

declare(strict_types=1);

namespace App\Repository\Association;

use App\Entity\Association\AssociationYear;
use App\Entity\Association\BoardMember;
use App\Entity\Register\Enums\BoardFunctions;
use DateTimeImmutable;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\QueryBuilder;
use Doctrine\ORM\Tools\Pagination\Paginator;
use Doctrine\Persistence\ManagerRegistry;
use SortDirection;

use function array_map;
use function array_unique;
use function array_values;
use function sort;

/**
 * @extends ServiceEntityRepository<BoardMember>
 */
class BoardMemberRepository extends ServiceEntityRepository
{
    use ActiveMemberTrait;

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct(
            $registry,
            BoardMember::class,
        );
    }

    /**
     * The members of the board whose term began in the given association year, as the SCIM board
     * group for that year. A board starts with the association year (July 1st), so the term's year
     * is the installation date's association year.
     * A hidden, expired or deleted member is in no group.
     *
     * @return list<int>
     */
    public function findMembersOfAssociationYear(int $firstYear): array
    {
        $year = AssociationYear::fromYear($firstYear);

        $qb = $this->createQueryBuilder('bm')
            ->select('IDENTITY(bm.member)')
            ->distinct()
            ->join(
                'bm.member',
                'm',
            )
            ->where('bm.installDate >= :start')
            ->andWhere('bm.installDate < :end')
            ->andWhere($this->activeMemberDql('m'))
            ->setParameter(
                'start',
                $year->getStartDate(),
                Types::DATETIME_IMMUTABLE,
            )
            ->setParameter(
                'end',
                AssociationYear::fromYear($firstYear + 1)->getStartDate(),
                Types::DATETIME_IMMUTABLE,
            );

        return array_values(array_map(
            static fn (array $row): int => (int) array_values($row)[0],
            $qb->getQuery()->getScalarResult(),
        ));
    }

    /**
     * The members of the board in office on a date: installed, not released and not discharged by
     * it. The same rule {@see \App\Entity\Association\Member::isCurrentBoard()} applies. A board
     * released at the association-year boundary therefore leaves the current board group on the
     * boundary itself, while the Plus groups keep the released-but-undischarged members until the
     * discharge.
     * A hidden, expired or deleted member is in no group.
     *
     * @return list<int>
     */
    public function findMembersByDate(DateTimeImmutable $date): array
    {
        $qb = $this->createQueryBuilder('bm')
            ->select('IDENTITY(bm.member)')
            ->distinct()
            ->join(
                'bm.member',
                'm',
            )
            ->where('bm.installDate <= :date')
            ->andWhere($this->activeMemberDql('m'))
            ->setParameter(
                'date',
                $date,
                Types::DATETIME_IMMUTABLE,
            );
        $this->notReleasedNorDischargedBy($qb);

        return array_values(array_map(
            static fn (array $row): int => (int) array_values($row)[0],
            $qb->getQuery()->getScalarResult(),
        ));
    }

    /**
     * The members currently serving in one board function: installed in it, not released and not
     * discharged. The same rule {@see \App\Entity\Association\Member::isCurrentBoard()} applies,
     * narrowed to the function. A released member is in the Plus group of the function instead,
     * so the two sets are disjoint.
     * A hidden, expired or deleted member is in no group.
     *
     * @return list<int>
     */
    public function findCurrentLidnrsByFunction(
        BoardFunctions $function,
        DateTimeImmutable $date,
    ): array {
        $qb = $this->createQueryBuilder('bm')
            ->select('IDENTITY(bm.member)')
            ->distinct()
            ->join(
                'bm.member',
                'm',
            )
            ->where('bm.function = :function')
            ->andWhere('bm.installDate <= :date')
            ->andWhere($this->activeMemberDql('m'))
            ->setParameter(
                'function',
                $function,
            )
            ->setParameter(
                'date',
                $date,
                Types::DATETIME_IMMUTABLE,
            );
        $this->notReleasedNorDischargedBy($qb);

        return array_values(array_map(
            static fn (array $row): int => (int) array_values($row)[0],
            $qb->getQuery()->getScalarResult(),
        ));
    }

    /**
     * The members released from one board function but not yet discharged: the transition in
     * which a secretary or treasurer keeps their register rights. The same rule
     * {@see \App\Entity\Association\Member::isReleasedButUndischargedSecretary()} applies,
     * generalized to any function.
     * A hidden, expired or deleted member is in no group.
     *
     * @return list<int>
     */
    public function findReleasedButUndischargedLidnrsByFunction(
        BoardFunctions $function,
        DateTimeImmutable $date,
    ): array {
        $qb = $this->createQueryBuilder('bm')
            ->select('IDENTITY(bm.member)')
            ->distinct()
            ->join(
                'bm.member',
                'm',
            )
            ->where('bm.function = :function')
            ->andWhere('bm.releaseDate <= :date')
            ->andWhere($this->activeMemberDql('m'))
            ->setParameter(
                'function',
                $function,
            )
            ->setParameter(
                'date',
                $date,
                Types::DATETIME_IMMUTABLE,
            );
        $qb->andWhere($qb->expr()->orX(
            $qb->expr()->isNull('bm.dischargeDate'),
            $qb->expr()->gt(
                'bm.dischargeDate',
                ':date',
            ),
        ));

        return array_values(array_map(
            static fn (array $row): int => (int) array_values($row)[0],
            $qb->getQuery()->getScalarResult(),
        ));
    }

    /**
     * The first years of every association year a board term began in, oldest first. This is what
     * the reconciliation enumerates the per-year BOARD_<n> groups from, so each board that ever
     * existed gets a group even when the current board group has already moved on.
     *
     * @return list<int>
     */
    public function findInstallationYears(): array
    {
        $dates = $this->createQueryBuilder('bm')
            ->select('bm.installDate')
            ->distinct()
            ->getQuery()
            ->getScalarResult();

        $years = array_map(
            static fn (array $row): int => AssociationYear::fromDate(
                $row['installDate'] instanceof DateTimeImmutable
                    ? $row['installDate']
                    : new DateTimeImmutable((string) $row['installDate']),
            )->getYear(),
            $dates,
        );

        sort($years);

        return array_values(array_unique($years));
    }

    /**
     * The board functions that have ever been installed, for the group enumeration. A function
     * nobody has held has no group.
     *
     * @return list<BoardFunctions>
     */
    public function findInstallationFunctions(): array
    {
        $rows = $this->createQueryBuilder('bm')
            ->select('bm.function AS function')
            ->distinct()
            ->getQuery()
            ->getScalarResult();

        return array_values(array_map(
            static fn (array $row): BoardFunctions => BoardFunctions::from((string) $row['function']),
            $rows,
        ));
    }

    /**
     * @return Paginator<BoardMember>
     */
    public function paginateBoardMembers(
        bool $includeFormer,
        bool $includeDeleted,
        int $page,
        int $pageSize,
    ): Paginator {
        $qb = $this->createQueryBuilder('bm');
        $qb->innerJoin(
            'bm.member',
            'm',
        )
            ->addSelect('m');

        if (!$includeFormer) {
            $qb->andWhere('bm.installDate <= CURRENT_TIMESTAMP()')
                ->andWhere($qb->expr()->orX(
                    $qb->expr()->isNull('bm.releaseDate'),
                    $qb->expr()->gt(
                        'bm.releaseDate',
                        'CURRENT_TIMESTAMP()',
                    ),
                ))
                ->andWhere($qb->expr()->orX(
                    $qb->expr()->isNull('bm.dischargeDate'),
                    $qb->expr()->gt(
                        'bm.dischargeDate',
                        'CURRENT_TIMESTAMP()',
                    ),
                ));
        }

        if (!$includeDeleted) {
            $qb->andWhere('m.deleted = false');
        }

        $qb->orderBy(
            'bm.installDate',
            SortDirection::Descending,
        )
            ->addOrderBy(
                'm.lidnr',
                SortDirection::Ascending,
            )
            ->addOrderBy(
                'bm.id',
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
     * The installations not released and not discharged by `:date`, the rule
     * {@see \App\Entity\Association\Member::isCurrentBoard()} applies to the release and the
     * discharge.
     */
    private function notReleasedNorDischargedBy(
        QueryBuilder $qb,
    ): void {
        $qb->andWhere($qb->expr()->andX(
            $qb->expr()->orX(
                $qb->expr()->isNull('bm.releaseDate'),
                $qb->expr()->gt(
                    'bm.releaseDate',
                    ':date',
                ),
            ),
            $qb->expr()->orX(
                $qb->expr()->isNull('bm.dischargeDate'),
                $qb->expr()->gt(
                    'bm.dischargeDate',
                    ':date',
                ),
            ),
        ));
    }
}
