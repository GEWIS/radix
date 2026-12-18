<?php

declare(strict_types=1);

namespace App\EventListener\Association;

use App\Entity\Register\Address;
use App\Entity\Register\Decision;
use App\Entity\Register\MailingList;
use App\Entity\Register\MailingListMember;
use App\Entity\Register\Meeting;
use App\Entity\Register\Member;
use App\Entity\Register\SubDecision;
use App\Service\Association\MeetingService;
use App\Service\Association\MemberService;
use App\Service\Association\MiscService;
use App\Service\Association\ProjectionState;
use App\Service\Association\SubDecisionService;
use App\Service\Scim\ScimSyncDispatcher;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\PostPersistEventArgs;
use Doctrine\ORM\Event\PostUpdateEventArgs;
use Doctrine\ORM\Events;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Exception\TransportException;

/**
 * Keeps the projection level with the register as the register is written.
 *
 * The projection is derived state, not a copy taken on a schedule: writing a member, a decision or a list here
 * writes the corresponding row there in the same request. `app:decision:generate` rebuilds the whole projection from
 * scratch and is for a first fill or a repair, not for keeping it current.
 */
#[AsDoctrineListener(
    event: Events::postPersist,
    connection: 'register',
)]
#[AsDoctrineListener(
    event: Events::postUpdate,
    connection: 'register',
)]
final class RegisterUpdateListener
{
    public function __construct(
        private readonly ProjectionState $state,
        private readonly MeetingService $meetingService,
        private readonly MemberService $memberService,
        private readonly MiscService $miscService,
        private readonly SubDecisionService $subDecisionService,
        #[Autowire(service: 'doctrine.orm.application_entity_manager')]
        private readonly EntityManagerInterface $emWeb,
        private readonly ScimSyncDispatcher $scimSync,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function postPersist(PostPersistEventArgs $args): void
    {
        $this->project($args->getObject());
    }

    public function postUpdate(PostUpdateEventArgs $args): void
    {
        $this->project($args->getObject());
    }

    private function project(object $entity): void
    {
        if (!$this->state->isEnabled()) {
            return;
        }

        switch (true) {
            case $entity instanceof Address:
                $this->memberService->generateAddress($entity);
                break;

            case $entity instanceof Member:
                $this->memberService->generateMember($entity);
                break;

            case $entity instanceof Meeting:
                $this->meetingService->generateMeeting($entity);
                break;

            case $entity instanceof Decision:
                $this->meetingService->generateDecision($entity);
                break;

            case $entity instanceof SubDecision:
                $subDecision = $this->meetingService->generateSubDecision($entity);
                $this->subDecisionService->generateRelated($subDecision);
                $this->emWeb->persist($subDecision);
                // Reached before or after the decision itself when one is recorded; either order ends up with the
                // same text.
                $this->meetingService->refreshDecisionContent($entity->decision);
                break;

            case $entity instanceof MailingList:
                $this->miscService->generateList($entity);
                break;

            case $entity instanceof MailingListMember:
                // A subscription marked for deletion is removed from the projection rather than written to it.
                if ($entity->toBeDeleted) {
                    $this->miscService->deleteListMembership($entity);
                } else {
                    $this->miscService->generateListMembership($entity);
                }

                break;

            default:
                return;
        }

        if ($this->state->isProjecting()) {
            return;
        }

        $this->state->beginProjecting();

        try {
            $this->emWeb->flush();
        } finally {
            $this->state->endProjecting();
        }

        // The projection of the write is committed; the SCIM target gets the same write as a
        // message, which the handlers re-read from the register. A broker that is down must not
        // fail the register write: the message is lost, and the nightly reconciliation is the
        // recovery path.
        try {
            match (true) {
                $entity instanceof Member => $this->scimSync->memberChanged($entity->lidnr),
                $entity instanceof SubDecision => $this->scimSync->subDecisionChanged($entity),
                default => null,
            };
        } catch (TransportException $exception) {
            $this->logger->warning(
                'SCIM dispatch failed; the nightly reconciliation recovers: {reason}',
                ['reason' => $exception->getMessage()],
            );
        }
    }
}
