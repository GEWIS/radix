<?php

declare(strict_types=1);

namespace App\Repository\Association;

use App\Entity\Association\BodyLabel;
use App\Repository\Application\FindsLabelsTrait;
use App\Repository\Application\LabelRepositoryInterface;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<BodyLabel>
 */
class BodyLabelRepository extends ServiceEntityRepository implements LabelRepositoryInterface
{
    use FindsLabelsTrait;

    public function __construct(
        ManagerRegistry $registry,
    ) {
        parent::__construct(
            $registry,
            BodyLabel::class,
        );
    }
}
