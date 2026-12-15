<?php

declare(strict_types=1);

namespace App\Repository\Register;

use App\Entity\Register\SubDecision\Annulment;
use Doctrine\ORM\QueryBuilder;

/**
 * The "this decision has not been annulled" predicate, for queries over a subdecision aliased in the outer query:
 * no annulment targets a decision of the same meeting, point and number. Register-side only; both users share the
 * register entity manager.
 */
trait WhereNotAnnulledTrait
{
    /**
     * Constrain a query to subdecisions whose decision was not annulled.
     *
     * An annulled decision has no effect: an annulled installation is not a current one, and an annulled discharge
     * does not end an installation that is.
     *
     * @param non-empty-string $alias alias of the subdecision to constrain, in $qb.
     */
    private function whereNotAnnulled(
        QueryBuilder $qb,
        string $alias,
    ): void {
        $annulment = 'annulment_' . $alias;
        $target = 'target_' . $alias;

        $qba = $this->getEntityManager()->createQueryBuilder();
        $qba->select($annulment)
            ->from(
                Annulment::class,
                $annulment,
            )
            ->join(
                $annulment . '.target',
                $target,
            )
            ->where($target . '.meeting_type = ' . $alias . '.meeting_type')
            ->andWhere($target . '.meeting_number = ' . $alias . '.meeting_number')
            ->andWhere($target . '.point = ' . $alias . '.decision_point')
            ->andWhere($target . '.number = ' . $alias . '.decision_number');

        $qb->andWhere($qb->expr()->not(
            $qb->expr()->exists($qba->getDQL()),
        ));
    }
}
