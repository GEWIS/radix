<?php

declare(strict_types=1);

namespace App\Repository\User;

use App\Entity\User\ExternalApp;
use App\Util\Pagination;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

use function mb_strtolower;
use function min;
use function trim;

/**
 * @extends ServiceEntityRepository<ExternalApp>
 */
class ExternalAppRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct(
            $registry,
            ExternalApp::class,
        );
    }

    /**
     * One page of the registered applications, ordered by app id so paging is stable, with the numbers the
     * pagination controls need; an empty search means every application.
     *
     * @return array{items: ExternalApp[], total: int, page: int, totalPages: int}
     */
    public function findPage(
        string $search,
        int $page,
        int $pageSize,
    ): array {
        $total = $this->countAll($search);
        $totalPages = Pagination::totalPages(
            $total,
            $pageSize,
        );
        $page = min(
            Pagination::page($page),
            $totalPages,
        );

        /** @var list<ExternalApp> $items */
        $items = $this->pageAll($search)
            ->orderBy(
                'a.appId',
                'ASC',
            )
            ->setFirstResult(($page - 1) * $pageSize)
            ->setMaxResults($pageSize)
            ->getQuery()
            ->getResult();

        return [
            'items' => $items,
            'total' => $total,
            'page' => $page,
            'totalPages' => $totalPages,
        ];
    }

    public function countAll(string $search): int
    {
        return (int) $this->pageAll($search)
            ->select('COUNT(a.id)')
            ->getQuery()
            ->getSingleScalarResult();
    }

    private function pageAll(string $search): QueryBuilder
    {
        $qb = $this->createQueryBuilder('a');

        $search = trim($search);
        if ('' !== $search) {
            $qb->andWhere(
                $qb->expr()->like(
                    'LOWER(a.appId)',
                    ':needle',
                ),
            )
                ->setParameter(
                    'needle',
                    '%' . mb_strtolower($search) . '%',
                );
        }

        return $qb;
    }

    public function findByAppId(string $appId): ?ExternalApp
    {
        return $this->findOneBy(
            [
                'appId' => $appId,
            ],
        );
    }
}
