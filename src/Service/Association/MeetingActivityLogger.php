<?php

declare(strict_types=1);

namespace App\Service\Association;

use App\Entity\Association\Enums\MeetingActivityVerbs;
use App\Entity\Association\Meeting;
use App\Entity\Association\MeetingActivityLog;
use App\Entity\User\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Records one activity feed entry. Only persists; the calling service flushes together with the change itself.
 */
final readonly class MeetingActivityLogger
{
    public function __construct(
        #[Autowire(service: 'doctrine.orm.application_entity_manager')]
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function log(
        ?User $actor,
        ?Meeting $meeting,
        MeetingActivityVerbs $verb,
        string $subject,
    ): void {
        $entry = new MeetingActivityLog();
        $entry->actor = $actor;
        $entry->meeting = $meeting;
        $entry->verb = $verb;
        $entry->subject = $subject;

        $this->entityManager->persist($entry);
    }
}
