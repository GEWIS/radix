<?php

declare(strict_types=1);

namespace App\Repository\Application;

use App\Entity\Application\Notification;
use App\Entity\User\Enums\UserRoles;
use App\Entity\User\NotificationInteraction;
use App\Entity\User\User;
use DateTimeImmutable;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\ManagerRegistry;
use SortDirection;

/**
 * @template-extends ServiceEntityRepository<Notification>
 */
class NotificationRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct(
            $registry,
            Notification::class,
        );
    }

    /**
     * The most recent notifications within the window that this user may see, newest first: everything addressed to
     * nobody in particular, everything addressed to them, and everything addressed to a role they have.
     *
     * Anything the viewer has cleared away is excluded here rather than afterwards, so the limit counts what they will
     * actually be shown: clearing ten notifications must not leave them with an empty centre while older ones are
     * still within the window.
     *
     * Deliberately not result-cached: the list is per-member, so the saving is small, and a cached list would outlive
     * an instruction to refresh the notification centre.
     *
     * @param UserRoles[] $roles every role the viewer has, hierarchy included
     *
     * @return Notification[]
     */
    public function findRecentFor(
        DateTimeImmutable $since,
        User $viewer,
        array $roles,
        int $limit,
    ): array {
        return $this->createQueryBuilder('n')
            ->where('n.createdAt > :since')
            ->andWhere(
                'n.recipientUser = :viewer'
                . ' OR n.recipientRole IN (:roles)'
                . ' OR (n.recipientUser IS NULL AND n.recipientRole IS NULL)',
            )
            ->andWhere(
                'NOT EXISTS ('
                . 'SELECT 1 FROM ' . NotificationInteraction::class . ' i '
                . 'WHERE i.notification = n AND i.user = :viewer AND i.dismissedAt IS NOT NULL'
                . ')',
            )
            ->setParameter(
                'since',
                $since,
                Types::DATETIME_IMMUTABLE,
            )
            ->setParameter(
                'viewer',
                $viewer->lidnr,
            )
            ->setParameter(
                'roles',
                $roles,
            )
            ->orderBy(
                'n.createdAt',
                SortDirection::Descending,
            )
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }
}
