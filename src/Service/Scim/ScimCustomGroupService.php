<?php

declare(strict_types=1);

namespace App\Service\Scim;

use App\Entity\User\Group;
use App\Message\Scim\SyncGroupMessage;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Persists a custom group and queues its first sync. The group's source key needs its id, so the
 * row is flushed before the key is assigned and flushed again.
 */
final readonly class ScimCustomGroupService
{
    public function __construct(
        #[Autowire(service: 'doctrine.orm.application_entity_manager')]
        private EntityManagerInterface $entityManager,
        private MessageBusInterface $messageBus,
    ) {
    }

    public function create(Group $group): void
    {
        $this->entityManager->persist($group);
        $this->entityManager->flush();

        $group->sourceKey = ScimGroupKey::customExternalId((int) $group->id);
        $this->entityManager->flush();

        $this->messageBus->dispatch(new SyncGroupMessage($group->sourceKey));
    }
}
