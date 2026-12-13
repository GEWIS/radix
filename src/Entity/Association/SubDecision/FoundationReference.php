<?php

declare(strict_types=1);

namespace App\Entity\Association\SubDecision;

use App\Doctrine\Query\Queryable;
use App\Entity\Association\SubDecision;
use App\Repository\Association\SubDecision\FoundationReferenceRepository;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\JoinColumn;
use Doctrine\ORM\Mapping\ManyToOne;

/**
 * Reference to organ foundation.
 *
 * Not for direct use; it is in the inheritance map only so it can be used as a mappable entity.
 */
#[Entity(repositoryClass: FoundationReferenceRepository::class)]
#[Queryable]
abstract class FoundationReference extends SubDecision
{
    /**
     * Reference to foundation of organ.
     */
    #[ManyToOne(
        targetEntity: Foundation::class,
        inversedBy: 'references',
        cascade: ['persist'],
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
        referencedColumnName: 'decision_point',
    )]
    #[JoinColumn(
        name: 'r_decision_number',
        referencedColumnName: 'decision_number',
    )]
    #[JoinColumn(
        name: 'r_sequence',
        referencedColumnName: 'sequence',
    )]
    public Foundation $foundation;
}
