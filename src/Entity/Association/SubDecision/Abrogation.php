<?php

declare(strict_types=1);

namespace App\Entity\Association\SubDecision;

use App\Doctrine\Query\Queryable;
use App\Repository\Association\SubDecision\AbrogationRepository;
use Doctrine\ORM\Mapping\Entity;

/**
 * Abrogation of an organ.
 */
#[Entity(repositoryClass: AbrogationRepository::class)]
#[Queryable]
class Abrogation extends FoundationReference
{
}
