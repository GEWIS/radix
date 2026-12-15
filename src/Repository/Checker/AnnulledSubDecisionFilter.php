<?php

declare(strict_types=1);

namespace App\Repository\Checker;

use App\Entity\Register\SubDecision;
use App\Entity\Register\SubDecision\Annulment;
use Doctrine\ORM\EntityManagerInterface;
use Override;
use Symfony\Contracts\Service\ResetInterface;

use function spl_object_id;

/**
 * Removes subdecisions that were annulled from the results of the checker queries.
 *
 * Not backed by a single entity: it reads every annulment and works on subdecisions of any type.
 */
class AnnulledSubDecisionFilter implements ResetInterface
{
    /** @var array<int, SubDecision>|null Annulled subdecisions, keyed by object id. */
    private ?array $deleted = null;

    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

    /** Object ids are only meaningful in the identity map of the request that produced them. */
    #[Override]
    public function reset(): void
    {
        $this->deleted = null;
    }

    /**
     * Filters an array of subdecisions to find decisions that are still valid
     *
     * @template TSubDecision of SubDecision
     *
     * @param TSubDecision[] $subDecisions array to be filtered
     *
     * @return TSubDecision[] after it was filtered
     */
    public function filterDeleted(array $subDecisions): array
    {
        $deleted = $this->getDeleted();

        foreach ($subDecisions as $key => $dec) {
            // Keyed by object id, so that two subdecisions that merely look alike are not mistaken for one another.
            if (!isset($deleted[spl_object_id($dec)])) {
                continue;
            }

            unset($subDecisions[$key]);
        }

        return $subDecisions;
    }

    /**
     * Return all subdecisions that are deleted, keyed by object id.
     *
     * @return array<int, SubDecision>
     */
    private function getDeleted(): array
    {
        // Determined once: the set cannot change while the checker runs.
        if (null === $this->deleted) {
            $qb = $this->em->getRepository(Annulment::class)->createQueryBuilder('d');

            /** @var Annulment[] $deletions */
            $deletions = $qb->getQuery()->getResult();

            $deleted = [];
            foreach ($deletions as $del) {
                if (!$this->isValid($del)) {
                    continue;
                }

                foreach ($del->target->getSubdecisions() as $subDecision) {
                    $deleted[spl_object_id($subDecision)] = $subDecision;
                }
            }

            $this->deleted = $deleted;
        }

        return $this->deleted;
    }

    /**
     * Checks if an annulment decision is still valid (i.e. is not annulled).
     *
     * @param Annulment $d Annulment decision
     *
     * @return bool whether the annulment decision is still valid
     */
    private function isValid(Annulment $d): bool
    {
        $decision = $d->decision;

        $annulment = $decision->annulledBy;

        if (null === $annulment) {
            return true;
        }

        return !$this->isValid($annulment);
    }
}
