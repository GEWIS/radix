<?php

declare(strict_types=1);

namespace App\Repository\Association\SubDecision\Board;

use App\Entity\Association\SubDecision\Board\Candidacy;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Candidacy>
 */
class CandidacyRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct(
            $registry,
            Candidacy::class,
        );
    }
}
