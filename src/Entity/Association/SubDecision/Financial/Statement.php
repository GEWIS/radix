<?php

declare(strict_types=1);

namespace App\Entity\Association\SubDecision\Financial;

use App\Doctrine\Query\Queryable;
use App\Repository\Association\SubDecision\Financial\StatementRepository;
use Doctrine\ORM\Mapping\Entity;

#[Entity(repositoryClass: StatementRepository::class)]
#[Queryable]
class Statement extends Budget
{
}
