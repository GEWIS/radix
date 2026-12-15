<?php

declare(strict_types=1);

namespace App\Repository\Checker;

use App\Entity\Register\Meeting;
use App\Entity\Register\SubDecision\Abrogation;
use App\Entity\Register\SubDecision\Foundation;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Foundation>
 */
class BodyRepository extends ServiceEntityRepository
{
    use DuringMeetingTrait;

    public function __construct(
        ManagerRegistry $registry,
        private readonly AnnulledSubDecisionFilter $filter,
    ) {
        parent::__construct(
            $registry,
            Foundation::class,
        );
    }

    /**
     * Returns an array of names of all bodies created before or during $meeting
     *
     * @param Meeting $meeting Meeting to check for
     *
     * @return Foundation[]
     */
    public function getAllBodyFoundations(Meeting $meeting): array
    {
        $qb = $this->createQueryBuilder('f');

        $qb->where('m.date <= :meeting_date')
            ->innerJoin(
                'f.decision',
                'd',
            )
            ->innerJoin(
                'd.meeting',
                'm',
            )
            ->setParameter(
                'meeting_date',
                $meeting->date->format('Y-m-d'),
            );

        /** @var Foundation[] $result */
        $result = $qb->getQuery()->getResult();

        return $this->filter->filterDeleted($result);
    }

    /**
     * Returns an array of all names of bodies discharged before or during $meeting
     *
     * @param Meeting $meeting Meeting to check for
     *
     * @return Abrogation[]
     */
    public function getAllBodyAbrogations(Meeting $meeting): array
    {
        $qb = $this->getEntityManager()->getRepository(Abrogation::class)->createQueryBuilder('a');

        $qb->where('m.date <= :meeting_date')
            ->innerJoin(
                'a.foundation',
                'f',
            )
            ->innerJoin(
                'a.decision',
                'd',
            )
            ->innerJoin(
                'd.meeting',
                'm',
            )
            ->setParameter(
                'meeting_date',
                $meeting->date->format('Y-m-d'),
            );

        /** @var Abrogation[] $result */
        $result = $qb->getQuery()->getResult();

        return $this->filter->filterDeleted($result);
    }

    /**
     * Returns all the bodies created at a meeting
     *
     * @param Meeting $meeting The meeting the body is created at
     *
     * @return Foundation[]
     */
    public function getBodiesCreatedAtMeeting(Meeting $meeting): array
    {
        $qb = $this->duringMeeting(
            $this->createQueryBuilder('f'),
            'f',
            $meeting,
        );

        /** @var Foundation[] $result */
        $result = $qb->getQuery()->getResult();

        return $this->filter->filterDeleted($result);
    }
}
