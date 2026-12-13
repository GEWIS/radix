<?php

declare(strict_types=1);

namespace App\Repository\Association\SubDecision;

use App\Entity\Association\SubDecision\FoundationReference;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<FoundationReference>
 */
class FoundationReferenceRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct(
            $registry,
            FoundationReference::class,
        );
    }
}
