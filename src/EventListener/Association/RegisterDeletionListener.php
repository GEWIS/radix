<?php

declare(strict_types=1);

namespace App\EventListener\Association;

use App\Entity\Association\Member as ProjectionMember;
use App\Entity\Register\Address;
use App\Entity\Register\Decision;
use App\Entity\Register\MailingList;
use App\Entity\Register\MailingListMember;
use App\Entity\Register\Meeting;
use App\Entity\Register\Member;
use App\Service\Association\MeetingService;
use App\Service\Association\MemberService;
use App\Service\Association\MiscService;
use App\Service\Association\ProjectionState;
use App\Service\Scim\ScimSyncDispatcher;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\PreRemoveEventArgs;
use Doctrine\ORM\Events;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Exception\TransportException;

/**
 * Removes from the projection what is removed from the register.
 *
 * Before the removal rather than after it, because what has to be removed from the projection is determined from the
 * entity while its relations are still readable.
 */
#[AsDoctrineListener(
    event: Events::preRemove,
    connection: 'register',
)]
final class RegisterDeletionListener
{
    public function __construct(
        private readonly ProjectionState $state,
        private readonly MeetingService $meetingService,
        private readonly MemberService $memberService,
        private readonly MiscService $miscService,
        #[Autowire(service: 'doctrine.orm.application_entity_manager')]
        private readonly EntityManagerInterface $emWeb,
        private readonly ScimSyncDispatcher $scimSync,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function preRemove(PreRemoveEventArgs $args): void
    {
        if (!$this->state->isEnabled()) {
            return;
        }

        $entity = $args->getObject();
        $scimGroupRefs = [];
        $bodyRemovalPlan = [
            'deleteRemoteIds' => [],
            'ancestorKeys' => [],
        ];
        $memberScimId = null;

        switch (true) {
            case $entity instanceof Address:
                $this->memberService->deleteAddress($entity);
                break;

            case $entity instanceof Member:
                // A member any decision still names is stripped of their data rather than deleted, so what arrives
                // here is a member the projection is free to drop; the rest of what the site stores about them is
                // removed with the row. The SCIM groups and id are read while the projection still contains the member.
                $scimGroupRefs = $this->scimSync->refsForMember($entity->lidnr);
                $projectionMember = $this->emWeb->find(
                    ProjectionMember::class,
                    $entity->lidnr,
                );
                $memberScimId = $projectionMember?->scimId;
                $this->memberService->deleteMember($entity);
                break;

            case $entity instanceof Meeting:
                // Nothing removes a meeting, and what removing one should do to the decisions projected from it has
                // never been decided, so it is refused rather than half-done.
                throw new RuntimeException('Deleting a meeting from the projection is not implemented');

            case $entity instanceof Decision:
                $scimGroupRefs = $this->scimSync->refsForDecision($entity);
                $bodyRemovalPlan = $this->scimSync->bodyRemovalPlanForDecision($entity);
                $this->meetingService->deleteDecision($entity);
                break;

            case $entity instanceof MailingList:
                $this->miscService->deleteList($entity);
                break;

            case $entity instanceof MailingListMember:
                $this->miscService->deleteListMembership($entity);
                break;

            default:
                return;
        }

        $this->emWeb->flush();

        if (
            !($entity instanceof Member)
            && !($entity instanceof Decision)
        ) {
            return;
        }

        // A broker that is down must not fail the register write: the messages are lost, and the
        // nightly reconciliation is the recovery path.
        try {
            if ($entity instanceof Member) {
                $this->scimSync->memberRemoved(
                    $scimGroupRefs,
                    $memberScimId,
                    $entity->lidnr,
                );
            } else {
                if ([] !== $scimGroupRefs) {
                    $this->scimSync->groupRefsChanged($scimGroupRefs);
                }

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
