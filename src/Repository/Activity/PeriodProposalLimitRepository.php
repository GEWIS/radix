<?php

declare(strict_types=1);

namespace App\Repository\Activity;

use App\Entity\Activity\OptionPeriod;
use App\Entity\Activity\PeriodProposalLimit;
use App\Entity\Association\Body;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use SortDirection;

/**
 * @extends ServiceEntityRepository<PeriodProposalLimit>
 */
class PeriodProposalLimitRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct(
            $registry,
            PeriodProposalLimit::class,
        );
    }

    public function findForPeriodAndBody(
        OptionPeriod $period,
        Body $body,
    ): ?PeriodProposalLimit {
        return $this->findOneBy([
            'period' => $period,
            'body' => $body,
        ]);
    }

    /**
     * The overrides in one period for a set of bodies, keyed by body.
     *
     * @param Body[] $bodies
     *
     * @return array<int, PeriodProposalLimit>
     */
    public function findForPeriodAndBodies(
        OptionPeriod $period,
        array $bodies,
    ): array {
        if ([] === $bodies) {
            return [];
        }

        $limits = $this->createQueryBuilder('l')
            ->where('l.period = :period')
            ->andWhere('l.body IN (:bodies)')
            ->setParameter(
                'period',
                $period,
            )
            ->setParameter(
                'bodies',
                $bodies,
            )
            ->getQuery()
            ->getResult();

        $byBody = [];
        foreach ($limits as $limit) {
            $bodyId = $limit->body->id;

            if (null === $bodyId) {
                continue;
            }

            $byBody[$bodyId] = $limit;
        }

        return $byBody;
    }

    /**
     * @return PeriodProposalLimit[]
     */
    public function findForPeriod(OptionPeriod $period): array
    {
        return $this->createQueryBuilder('l')
            ->select(
                'l',
                'o',
            )
            ->join(
                'l.body',
                'o',
            )
            ->where('l.period = :period')
            ->setParameter(
                'period',
                $period,
            )
            ->orderBy(
                'o.abbr',
                SortDirection::Ascending,
            )
            ->getQuery()
            ->getResult();
    }
}
