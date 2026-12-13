<?php

declare(strict_types=1);

namespace App\Entity\Association\SubDecision;

use App\Doctrine\Query\Queryable;
use App\Entity\Association\SubDecision;
use App\Repository\Association\SubDecision\OtherRepository;
use Doctrine\ORM\Mapping\Entity;

/**
 * Entity for undefined decisions.
 */
#[Entity(repositoryClass: OtherRepository::class)]
#[Queryable]
class Other extends SubDecision
{
}
