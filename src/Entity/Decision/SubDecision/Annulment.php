<?php

declare(strict_types=1);

namespace App\Entity\Decision\SubDecision;

use App\Doctrine\Query\Queryable;
use App\Entity\Decision\Decision;
use App\Entity\Decision\SubDecision;
use App\Repository\Decision\SubDecision\AnnulmentRepository;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\JoinColumn;
use Doctrine\ORM\Mapping\OneToOne;

/**
 * Annulling a decision.
 *
 * The referenced decision is annulled, as if it never existed. Annulling a decision that annuls another is
 * undefined behaviour.
 */
#[Entity(repositoryClass: AnnulmentRepository::class)]
#[Queryable]
class Annulment extends SubDecision
{
    /**
     * Reference to the annulment of a decision.
     */
    #[OneToOne(
        targetEntity: Decision::class,
        inversedBy: 'annulledBy',
    )]
    #[JoinColumn(
        name: 'r_meeting_type',
        referencedColumnName: 'meeting_type',
    )]
    #[JoinColumn(
        name: 'r_meeting_number',
        referencedColumnName: 'meeting_number',
    )]
    #[JoinColumn(
        name: 'r_decision_point',
        referencedColumnName: 'point',
    )]
    #[JoinColumn(
        name: 'r_decision_number',
        referencedColumnName: 'number',
    )]
    public Decision $target;
}
