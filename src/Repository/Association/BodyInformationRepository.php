<?php

declare(strict_types=1);

namespace App\Repository\Association;

use App\Entity\Association\Body;
use App\Entity\Association\BodyInformation;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<BodyInformation>
 */
class BodyInformationRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct(
            $registry,
            BodyInformation::class,
        );
    }

    /**
     * The page belonging to this body, or null while no page has been created.
     */
    public function findForBody(Body $body): ?BodyInformation
    {
        return $this->findOneBy(['body' => $body]);
    }
}
