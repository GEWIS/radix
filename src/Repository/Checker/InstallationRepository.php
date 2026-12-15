<?php

declare(strict_types=1);

namespace App\Repository\Checker;

use App\Entity\Register\Meeting;
use App\Entity\Register\SubDecision\Discharge;
use App\Entity\Register\SubDecision\Installation;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Installation>
 */
class InstallationRepository extends ServiceEntityRepository
{
    public function __construct(
        ManagerRegistry $registry,
        private readonly AnnulledSubDecisionFilter $filter,
    ) {
        parent::__construct(
            $registry,
            Installation::class,
        );
    }

    /**
     * Returns an array of all installations that are discharged again before or during $meeting
     *
     * @return Discharge[]
     */
    public function getAllInstallationsDischarged(Meeting $meeting): array
    {
        $qb = $this->getEntityManager()->getRepository(Discharge::class)->createQueryBuilder('d');

        /** @var Discharge[] $result */
        $result = $this->decisionAtOrBefore(
            $qb,
            'd',
            $meeting,
        )->getQuery()->getResult();

        return $this->filter->filterDeleted($result);
    }

    /**
     * Returns an array of all installations that have been done before or during `$meeting`.
     *
     * @return Installation[]
     */
    public function getAllInstallationsInstalled(Meeting $meeting): array
    {
        $qb = $this->createQueryBuilder('i');

        /** @var Installation[] $result */
        $result = $this->decisionAtOrBefore(
            $qb,
            'i',
            $meeting,
        )->getQuery()->getResult();

        return $this->filter->filterDeleted($result);
    }

    /**
     * The decisions taken at or before $meeting, reached through the given root's own decision.
     */
    private function decisionAtOrBefore(
        QueryBuilder $qb,
        string $rootAlias,
        Meeting $meeting,
    ): QueryBuilder {
        return $qb->where('m.date <= :meeting_date')
            ->innerJoin(
                $rootAlias . '.decision',
                'dec',
            )
            ->innerJoin(
                'dec.meeting',
                'm',
            )
            ->setParameter(
                'meeting_date',
                $meeting->date->format('Y-m-d'),
            );
    }
}
