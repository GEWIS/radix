<?php

declare(strict_types=1);

namespace App\Repository\Association;

use App\Entity\Association\Organ;
use App\Entity\Association\OrganInformation;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<OrganInformation>
 */
class OrganInformationRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct(
            $registry,
            OrganInformation::class,
        );
    }

    /**
     * The page belonging to this body, or null while no page has been created.
     */
    public function findForOrgan(Organ $organ): ?OrganInformation
    {
        return $this->findOneBy(['organ' => $organ]);
    }
}
