<?php

declare(strict_types=1);

namespace App\Repository\User;

use App\Entity\User\GroupPermission;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

use function array_map;

/**
 * @extends ServiceEntityRepository<GroupPermission>
 */
class GroupPermissionRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct(
            $registry,
            GroupPermission::class,
        );
    }

    /**
     * The ids of the bodies allowed to manage association-wide groups.
     *
     * @return list<int>
     */
    public function findAllowedBodyIds(): array
    {
        return array_map(
            static fn (GroupPermission $permission): int => (int) $permission->body->id,
            $this->findAll(),
        );
    }

    public function findByOrganId(
        int $bodyId,
    ): ?GroupPermission {
        return $this->findOneBy(
            [
                'body' => $bodyId,
            ],
        );
    }
}
