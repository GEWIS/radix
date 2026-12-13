<?php

declare(strict_types=1);

namespace App\Entity\Association\SubDecision;

use App\Doctrine\Query\Queryable;
use App\Repository\Association\SubDecision\ContinuationRepository;
use Doctrine\ORM\Mapping\Entity;

/**
 * The continuation of a body.
 */
#[Entity(repositoryClass: ContinuationRepository::class)]
#[Queryable]
class Continuation extends FoundationReference
{
}
