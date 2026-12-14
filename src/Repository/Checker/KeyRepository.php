<?php

declare(strict_types=1);

namespace App\Repository\Checker;

use App\Entity\Register\Meeting;
use App\Entity\Register\SubDecision\Key\Granting;
use App\Entity\Register\SubDecision\Key\Withdrawal;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;

/**
 * Queries over the key code grantings and withdrawals of a meeting.
 *
 * Grantings and withdrawals are separate entities of which neither owns the other, so this is a query service
 * instead of a repository bound to one of them.
 */
class KeyRepository
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly AnnulledSubDecisionFilter $filter,
    ) {
    }

    /**
     * Returns all the key code grantings in a meeting
     *
     * @return Granting[]
     */
    public function findKeysGrantedDuringMeeting(Meeting $meeting): array
    {
        $qb = $this->em->getRepository(Granting::class)->createQueryBuilder('k');

        /** @var Granting[] $result */
        $result = $this->duringMeeting(
            $qb,
            $meeting,
        )->getQuery()->getResult();

        return $this->filter->filterDeleted($result);
    }

    /**
     * Returns all the key code withdrawals in a meeting
     *
     * @return Withdrawal[]
     */
    public function findKeysWithdrawnDuringMeeting(Meeting $meeting): array
    {
        $qb = $this->em->getRepository(Withdrawal::class)->createQueryBuilder('k');

        /** @var Withdrawal[] $result */
        $result = $this->duringMeeting(
            $qb,
            $meeting,
        )->getQuery()->getResult();

        return $this->filter->filterDeleted($result);
    }

    private function duringMeeting(
        QueryBuilder $qb,
        Meeting $meeting,
    ): QueryBuilder {
        return $qb->innerJoin(
            'k.decision',
            'd',
        )
            ->innerJoin(
                'd.meeting',
                'm',
            )
            ->where('m.number = :meeting_number')
            ->andWhere('m.type = :meeting_type')
            ->setParameter(
                'meeting_number',
                $meeting->getNumber(),
            )
            ->setParameter(
                'meeting_type',
                $meeting->type,
            );
    }
}
