<?php

declare(strict_types=1);

namespace App\Repository\User;

use App\Entity\User\ApiPrincipal;
use DateTimeImmutable;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use SensitiveParameter;
use Throwable;

use function count;
use function mb_strtolower;
use function trim;

/**
 * @extends ServiceEntityRepository<ApiPrincipal>
 */
class ApiPrincipalRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct(
            $registry,
            ApiPrincipal::class,
        );
    }

    /**
     * @return list<ApiPrincipal>
     */
    public function findPage(
        int $offset,
        int $limit,
        string $search = '',
    ): array {
        /** @var list<ApiPrincipal> $results */
        $results = $this->pageAll($search)
            ->orderBy(
                'p.id',
                'ASC',
            )
            ->setFirstResult($offset)
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();

        return $results;
    }

    public function countAll(string $search = ''): int
    {
        return (int) $this->pageAll($search)
            ->select('COUNT(p.id)')
            ->getQuery()
            ->getSingleScalarResult();
    }

    private function pageAll(string $search): QueryBuilder
    {
        $qb = $this->createQueryBuilder('p');

        $search = trim($search);
        if ('' !== $search) {
            $qb->andWhere(
                $qb->expr()->orX(
                    $qb->expr()->like(
                        'LOWER(p.description)',
                        ':needle',
                    ),
                    $qb->expr()->like(
                        'LOWER(p.tokenHint)',
                        ':needle',
                    ),
                ),
            )
                ->setParameter(
                    'needle',
                    '%' . mb_strtolower($search) . '%',
                );
        }

        return $qb;
    }

    public function findByToken(
        #[SensitiveParameter]
        string $token,
    ): ?ApiPrincipal {
        /** @var ApiPrincipal[] $results */
        $results = $this->findBy(
            ['tokenHash' => ApiPrincipal::hash($token)],
            limit: 1,
        );

        return count($results) > 0
            ? $results[0]
            : null;
    }

    /**
     * Bookkeeping that nothing waits on: it runs on every authenticated request, so a write that fails must not fail
     * the request. Written straight through the connection rather than the unit of work, which would flush whatever
     * else is pending and let `TimestampableTrait::preUpdate()` rewrite the administrative `updatedAt`.
     */
    public function stampUsage(ApiPrincipal $principal): void
    {
        $today = new DateTimeImmutable('today');
        $id = $principal->id;

        if (
            null === $id
            || $today->format('Y-m-d') === $principal->lastUsedAt?->format('Y-m-d')
        ) {
            return;
        }

        $principal->markUsedOn($today);

        $manager = $this->getEntityManager();
        $metadata = $manager->getClassMetadata(ApiPrincipal::class);

        try {
            $manager->getConnection()->update(
                $metadata->getTableName(),
                [$metadata->getColumnName('lastUsedAt') => $today->format('Y-m-d')],
                [$metadata->getColumnName('id') => $id],
            );
        } catch (Throwable) {
            // A missed timestamp is not worth a failed request.
        }
    }

    public function persist(ApiPrincipal $principal): void
    {
        $this->getEntityManager()->persist($principal);
        $this->getEntityManager()->flush();
    }

    public function remove(ApiPrincipal $principal): void
    {
        $this->getEntityManager()->remove($principal);
        $this->getEntityManager()->flush();
    }
}
