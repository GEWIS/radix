<?php

declare(strict_types=1);

namespace App\Repository\User;

use App\Entity\User\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Override;
use Symfony\Bridge\Doctrine\Security\User\UserLoaderInterface;

use function is_numeric;
use function preg_match;
use function strtolower;

/**
 * @extends ServiceEntityRepository<User>
 */
class UserRepository extends ServiceEntityRepository implements UserLoaderInterface
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct(
            $registry,
            User::class,
        );
    }

    #[Override]
    public function loadUserByIdentifier(string $identifier): ?User
    {
        $qb = $this->createQueryBuilder('u');
        // `s` (settings) is fetch-joined because `User::$settings` is the inverse side of a one-to-one and would
        // otherwise be loaded eagerly in a separate query on every authenticated request.
        $qb->addSelect(
            'm',
            'r',
            's',
        )
            ->leftJoin(
                'u.roles',
                'r',
            )
            ->leftJoin(
                'u.settings',
                's',
            )
            ->join(
                'u.member',
                'm',
            );

        // Active members are used to logging in with `m{lidnr}`, so accept that form as well.
        if (
            1 === preg_match(
                '/^m(\d+)$/',
                $identifier,
                $matches,
            )
        ) {
            // Do not cast to int: lowercasing the identifier below would then need an extra check.
            $identifier = $matches[1];
        }

        if (!is_numeric($identifier)) {
            return null;
        }

        $qb->where('u.lidnr = :login')
            ->setParameter(
                'login',
                strtolower($identifier),
            );

        return $qb->getQuery()->getOneOrNullResult();
    }

    /**
     * Bulk-load users by lidnr, fetch-joining their roles and settings in the same query. Used by the admin users
     * overview to avoid the N+1 that the EAGER `User::$roles` mapping and the eager inverse `User::$settings`
     * one-to-one would otherwise produce when hydrating one user at a time.
     *
     * @param list<int> $lidnrs
     *
     * @return list<User>
     */
    public function findByLidnrsWithRoles(array $lidnrs): array
    {
        if ([] === $lidnrs) {
            return [];
        }

        /** @var list<User> $users */
        $users = $this->createQueryBuilder('u')
            ->leftJoin(
                'u.roles',
                'r',
            )
            ->addSelect('r')
            ->leftJoin(
                'u.settings',
                's',
            )
            ->addSelect('s')
            ->where('u.lidnr IN (:lidnrs)')
            ->setParameter(
                'lidnrs',
                $lidnrs,
            )
            ->getQuery()
            ->getResult();

        return $users;
    }
}
