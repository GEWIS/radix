<?php

declare(strict_types=1);

namespace App\Repository\Association;

use App\Entity\Association\BodyInformationRevision;
use App\Repository\Application\FindsRevisionsForReviewTrait;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<BodyInformationRevision>
 */
class BodyInformationRevisionRepository extends ServiceEntityRepository
{
    use FindsRevisionsForReviewTrait;

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct(
            $registry,
            BodyInformationRevision::class,
        );
    }

    /**
     * The pages waiting on the board, oldest first. The queue names each one by its body and shows what is live while
     * it waits, so the body and that revision are selected as well.
     *
     * @return BodyInformationRevision[]
     */
    public function findForReview(): array
    {
        $builder = $this->createQueryBuilder('r')
            ->addSelect(
                'i',
                'o',
                'a',
                'lr',
            )
            ->join(
                'r.bodyInformation',
                'i',
            )
            ->join(
                'i.body',
                'o',
            )
            ->leftJoin(
                'r.author',
                'a',
            )
            ->leftJoin(
                'i.liveRevision',
                'lr',
            );

        $this->whereAwaitingReview($builder);
        $this->orderOldestFirst($builder);

        return $builder->getQuery()
            ->getResult();
    }
}
