<?php

declare(strict_types=1);

namespace App\Repository\Photo;

use App\Entity\Photo\BodyTag;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Repository for {@see BodyTag}s, the body-linking tag subtype.
 *
 * @extends ServiceEntityRepository<BodyTag>
 */
class BodyTagRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct(
            $registry,
            BodyTag::class,
        );
    }

    /**
     * The tag of a given body on a given photo, if any.
     */
    public function findTag(
        int $photoId,
        int $bodyId,
    ): ?BodyTag {
        return $this->findOneBy(
            [
                'photo' => $photoId,
                'body' => $bodyId,
            ],
        );
    }

    /**
     * The body tags on a photo with their body fetched in the same query, so the viewer overlay can read each tagged
     * body's name without a per-tag lazy load.
     *
     * @return BodyTag[]
     */
    public function findByPhotoWithBody(int $photoId): array
    {
        return $this->createQueryBuilder('t')
            ->addSelect('o')
            ->join(
                't.body',
                'o',
            )
            ->where('t.photo = :photo')
            ->setParameter(
                'photo',
                $photoId,
            )
            ->getQuery()
            ->getResult();
    }
}
