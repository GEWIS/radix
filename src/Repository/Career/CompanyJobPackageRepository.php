<?php

declare(strict_types=1);

namespace App\Repository\Career;

use App\Entity\Career\CompanyJobPackage;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<CompanyJobPackage>
 */
class CompanyJobPackageRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct(
            $registry,
            CompanyJobPackage::class,
        );
    }
}
