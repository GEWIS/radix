<?php

declare(strict_types=1);

namespace App\Repository\User;

use App\Entity\User\User;
use App\Entity\User\UserReleaseSeen;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @template-extends ServiceEntityRepository<UserReleaseSeen>
 */
class UserReleaseSeenRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct(
            $registry,
            UserReleaseSeen::class,
        );
    }

    /**
     * @return array<string, true>
     */
    public function findSeenReleaseIds(User $user): array
    {
        /** @var list<string> $releaseIds */
        $releaseIds = $this->createQueryBuilder('seen')
            ->select('seen.releaseId')
            ->where('seen.user = :user')
            ->setParameter(
                'user',
                $user,
            )
            ->getQuery()
            ->getSingleColumnResult();

        $seen = [];
        foreach ($releaseIds as $releaseId) {
            $seen[$releaseId] = true;
        }

        return $seen;
    }
}
