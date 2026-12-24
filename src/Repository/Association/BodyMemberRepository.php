<?php

declare(strict_types=1);

namespace App\Repository\Association;

use App\Entity\Association\BodyMember;
use App\Entity\Register\Enums\InstallationFunctions;
use DateTimeImmutable;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\QueryBuilder;
use Doctrine\ORM\Tools\Pagination\Paginator;
use Doctrine\Persistence\ManagerRegistry;
use SortDirection;

use function array_map;
use function array_values;

/**
 * @extends ServiceEntityRepository<BodyMember>
 */
class BodyMemberRepository extends ServiceEntityRepository
{
    use ActiveMemberTrait;

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct(
            $registry,
            BodyMember::class,
        );
    }

    /**
     * @return Paginator<BodyMember>
     */
    public function paginateByBody(
        int $body,
        bool $includeDischarged,
        bool $includeDeleted,
        int $page,
        int $pageSize,
    ): Paginator {
        $qb = $this->createQueryBuilder('om');

        $qb->addSelect('m')
            ->innerJoin(
                'om.member',
                'm',
            )
            ->where('om.body = :body')
            ->setParameter(
                'body',
                $body,
            );

        if (!$includeDischarged) {
            $this->onlyCurrent($qb);
        }

        if (!$includeDeleted) {
            $qb->andWhere('m.deleted = false');
        }

        $qb->orderBy(
            'm.lidnr',
            SortDirection::Ascending,
        )
            ->addOrderBy(
                'om.id',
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
     * @return Paginator<BodyMember>
     */
    public function paginateByMember(
        int $lidnr,
        bool $includeDischarged,
        int $page,
        int $pageSize,
    ): Paginator {
        $qb = $this->createQueryBuilder('om');

        // `bodyInformation` is an inverse-side one-to-one, which Doctrine cannot proxy: without the join each
        // distinct body on the page costs one extra SELECT.
        $qb->addSelect('o')
            ->innerJoin(
                'om.body',
                'o',
            )
            ->addSelect('oi')
            ->leftJoin(
                'o.bodyInformation',
                'oi',
            )
            ->where('om.member = :lidnr')
            ->setParameter(
                'lidnr',
                $lidnr,
            );

        if (!$includeDischarged) {
            $this->onlyCurrent($qb);
        }

        $qb->orderBy(
            'o.abbr',
            SortDirection::Ascending,
        )
            ->addOrderBy(
                'om.id',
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
     * Every installation of the member, historical included, with the body and function it held.
     * Used to resync every group a member may have belonged to when their active state changes:
     * removing them from a past body or board year needs that group's key too.
     *
     * @return list<array{bodyId: int, function: InstallationFunctions}>
     */
    public function findAllFunctionRefsForMember(int $lidnr): array
    {
        return array_values(array_map(
            static fn (array $row): array => [
                'bodyId' => (int) $row['bodyId'],
                'function' => InstallationFunctions::from((string) $row['function']),
            ],
            $this->createQueryBuilder('om')
                ->select(
                    'IDENTITY(om.body) AS bodyId',
                    'om.function AS function',
                )
                ->where('om.member = :member')
                ->setParameter(
                    'member',
                    $lidnr,
                )
                ->getQuery()
                ->getScalarResult(),
        ));
    }

    /**
     * The members currently installed in the body. An inactive member of a fraternity is not a
     * member of the active body group, so they are excluded unless asked for; a function filter
     * narrows the set to the officeholders of one function.
     * A hidden, expired or deleted member is in no group.
     *
     * @return list<int>
     */
    public function findCurrentMemberLidnrs(
        int $bodyId,
        ?InstallationFunctions $function = null,
        bool $includeInactive = false,
    ): array {
        $qb = $this->createQueryBuilder('om')
            ->select('IDENTITY(om.member)')
            ->distinct()
            ->join(
                'om.member',
                'm',
            )
            ->andWhere('om.body = :body')
            ->andWhere($this->activeMemberDql('m'))
            ->setParameter(
                'body',
                $bodyId,
            );
        $this->functionFilter(
            $qb,
            $function,
            $includeInactive,
        );
        $this->onlyCurrent($qb);

        return array_values(array_map(
            static fn (array $row): int => (int) array_values($row)[0],
            $qb->getQuery()->getScalarResult(),
        ));
    }

    /**
     * The functions that ever had an installation in the body. A function that is no longer held
     * still needs its group reconciled to an empty membership.
     *
     * @return list<InstallationFunctions>
     */
    public function findFunctionsByBody(int $bodyId): array
    {
        $rows = $this->createQueryBuilder('om')
            ->select('om.function AS function')
            ->distinct()
            ->andWhere('om.body = :body')
            ->setParameter(
                'body',
                $bodyId,
            )
            ->getQuery()
            ->getScalarResult();

        return array_values(array_map(
            static fn (array $row): InstallationFunctions => InstallationFunctions::from((string) $row['function']),
            $rows,
        ));
    }

    /**
     * Every body's functions in one query, for the reconciliation's group enumeration.
     *
     * @return array<int, list<InstallationFunctions>>
     */
    public function findAllFunctionRefsByBody(): array
    {
        $rows = $this->createQueryBuilder('om')
            ->select(
                'IDENTITY(om.body) AS bodyId',
                'om.function AS function',
            )
            ->distinct()
            ->getQuery()
            ->getScalarResult();

        $functions = [];
        foreach ($rows as $row) {
            $functions[(int) $row['bodyId']][] = InstallationFunctions::from((string) $row['function']);
        }

        return $functions;
    }

    private function functionFilter(
        QueryBuilder $qb,
        ?InstallationFunctions $function,
        bool $includeInactive,
    ): void {
        if (null !== $function) {
            $qb->andWhere('om.function = :function')
                ->setParameter(
                    'function',
                    $function,
                );

            return;
        }

        if ($includeInactive) {
            return;
        }

        $qb->andWhere('om.function <> :inactive')
            ->setParameter(
                'inactive',
                InstallationFunctions::InactiveMember,
            );
    }

    private function onlyCurrent(QueryBuilder $qb): void
    {
        $qb->andWhere('om.installDate <= :now')
            ->andWhere($qb->expr()->orX(
                $qb->expr()->isNull('om.dischargeDate'),
                $qb->expr()->gte(
                    'om.dischargeDate',
                    ':now',
                ),
            ))
            ->setParameter(
                'now',
                new DateTimeImmutable(),
                Types::DATETIME_IMMUTABLE,
            );
    }
}
