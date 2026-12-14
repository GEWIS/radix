<?php

declare(strict_types=1);

namespace App\Repository\Checker;

use App\Entity\Register\Meeting;
use Doctrine\ORM\QueryBuilder;

/**
 * The "decided at this meeting" predicate for checker queries over a register entity whose decision belongs to a
 * meeting: join from the root entity through its decision to the meeting, and match that meeting's type and number.
 * Checker-side only; every query here runs over the register entity manager.
 */
trait DuringMeetingTrait
{
    /**
     * Constrain $qb to the rows whose decision was made at $meeting.
     *
     * @param non-empty-string $rootAlias alias of the root entity in $qb, the one with the decision relation.
     */
    private function duringMeeting(
        QueryBuilder $qb,
        string $rootAlias,
        Meeting $meeting,
    ): QueryBuilder {
        return $qb->innerJoin(
            $rootAlias . '.decision',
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
