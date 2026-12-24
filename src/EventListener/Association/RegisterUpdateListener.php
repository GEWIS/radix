<?php

declare(strict_types=1);

namespace App\EventListener\Association;

use App\Entity\Register\Address;
use App\Entity\Register\Decision;
use App\Entity\Register\MailingList;
use App\Entity\Register\MailingListMember;
use App\Entity\Register\Meeting;
use App\Entity\Register\Member as RegisterMember;
use App\Entity\Register\Membership as RegisterMembership;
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

use function array_intersect;
use function array_keys;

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
        $this->project(
            $args->getObject(),
            null,
        );
    }

    public function postUpdate(PostUpdateEventArgs $args): void
    {
        $entity = $args->getObject();
        $changeSet = $args->getObjectManager()->getUnitOfWork()->getEntityChangeSet($entity);

        $this->project(
            $entity,
            $changeSet,
        );
    }

    /**
     * @param array<string, mixed>|null $changeSet
     */
    private function project(
        object $entity,
        ?array $changeSet,
    ): void {
        if (!$this->state->isEnabled()) {
            return;
        }

        /** @var array{deleteRemoteIds: list<string>, ancestorKeys: list<string>} $bodyRemovalPlan */
        $bodyRemovalPlan = $entity instanceof SubDecision && !$this->state->isProjecting()
            ? $this->scimSync->bodyRemovalPlanForAnnulment($entity)
            : [
                'deleteRemoteIds' => [],
                'ancestorKeys' => [],
            ];

        switch (true) {
            case $entity instanceof Address:
                $this->memberService->generateAddress($entity);
                break;

            case $entity instanceof RegisterMember:
                $this->memberService->generateMember($entity);
                break;

            case $entity instanceof RegisterMembership:
                $this->memberService->generateMember($entity->member);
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

        $resyncGroupKeys = null;
        if (
            $entity instanceof RegisterMember
            && null !== $changeSet
            && [] !== array_intersect(
                array_keys($changeSet),
                [
                    'hidden',
                    'deleted',
                ],
            )
        ) {
            $resyncGroupKeys = $this->scimSync->refsForMember($entity->lidnr);
        } elseif ($entity instanceof RegisterMembership) {
            $resyncGroupKeys = $this->scimSync->refsForMember($entity->member->lidnr);
        }

        // The projection of the write is committed; handlers read it, not the register. A broker
        // that is down must not fail the register write: the message is lost, and the nightly
        // reconciliation is the recovery path.
        try {
            match (true) {
                $entity instanceof RegisterMember => $this->scimSync->memberChanged(
                    $entity->lidnr,
                    $resyncGroupKeys,
                ),
                $entity instanceof RegisterMembership => $this->scimSync->memberChanged(
                    $entity->member->lidnr,
                    $resyncGroupKeys,
                ),
                $entity instanceof SubDecision => $this->scimSync->subDecisionChanged($entity),
                default => null,
            };

            if ($entity instanceof SubDecision) {
                $this->scimSync->bodyGroupsRemoved($bodyRemovalPlan);
            }
        } catch (TransportException $exception) {
            $this->logger->warning(
                'SCIM dispatch failed; the nightly reconciliation recovers: {reason}',
                ['reason' => $exception->getMessage()],
            );
        }
    }
}
