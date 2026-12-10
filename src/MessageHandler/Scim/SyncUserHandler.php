<?php

declare(strict_types=1);

namespace App\MessageHandler\Scim;

use App\Entity\Association\Member;
use App\Exception\Scim\ScimException;
use App\Exception\Scim\ScimNotFoundException;
use App\Message\Scim\SyncGroupMessage;
use App\Message\Scim\SyncUserMessage;
use App\Repository\Association\MemberRepository;
use App\Service\Scim\ScimClientInterface;
use App\Service\Scim\ScimSyncDispatcher;
use App\Service\Scim\ScimUser;
use App\Service\Scim\UserScimMapper;
use App\Service\Scim\UserScimSource;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Pushes one member's account to the SCIM source. The message carries the id only and the handler
 * loads the state, so a redelivery arrives at the same result as the original. The register's
 * members are the source of truth: every member gets an account, whether or not they have a
 * website account. A member who is deleted or lapsed is synced inactive; a member the projection
 * no longer contains is left to the nightly reconciliation, which deactivates the account from
 * the source's own listing and needs no stored state for it. The memberships are resynced too,
 * because those groups could not include the member until this SCIM id existed.
 */
#[AsMessageHandler]
class SyncUserHandler
{
    public function __construct(
        private readonly ScimClientInterface $client,
        private readonly UserScimMapper $mapper,
        private readonly MemberRepository $memberRepository,
        private readonly ScimSyncDispatcher $scimSync,
        #[Autowire(service: 'doctrine.orm.application_entity_manager')]
        private readonly EntityManagerInterface $entityManager,
        private readonly MessageBusInterface $messageBus,
        private readonly LoggerInterface $logger,
        private readonly bool $scimEnabled,
    ) {
    }

    public function __invoke(SyncUserMessage $message): void
    {
        $lidnr = $message->getLidnr();

        if (!$this->scimEnabled) {
            $this->logger->debug(
                'SCIM is disabled; the account of member {lidnr} is not synced.',
                ['lidnr' => $lidnr],
            );

            return;
        }

        $member = $this->memberRepository->find($lidnr);
        if (null === $member) {
            // The member no longer exists. Nothing is removed remotely and nothing is pushed:
            // the nightly reconciliation deactivates the account from the source's own listing,
            // which is the idempotent place for it, because a hard-deleted member leaves no row
            // to store the deactivation on.
            $this->logger->debug(
                'SCIM sync skips member {lidnr}; they are no longer in the register, '
                . 'and deactivation is the reconciliation\'s job.',
                ['lidnr' => $lidnr],
            );

            return;
        }

        $scimUser = $this->mapper->map(UserScimSource::fromMember($member));
        $previousScimId = $member->scimId;

        try {
            $remoteId = $this->push(
                $member,
                $scimUser,
            );
        } catch (ScimException $exception) {
            // The error is recorded in the Messenger failed transport and the logs, not on the
            // member: a failed push leaves the SCIM id as it was, and a stale id next to a failed
            // transport entry is the per-object failure signal.
            $this->logger->warning(
                'SCIM user sync failed for member {lidnr} (remote id {remoteId}): {reason}',
                [
                    'lidnr' => $lidnr,
                    'remoteId' => $member->scimId,
                    'reason' => $exception->getMessage(),
                ],
            );

            throw $exception;
        }

        if (null === $remoteId) {
            $this->logger->error(
                'The SCIM source returned success without a remote id for member {lidnr}.',
                ['lidnr' => $lidnr],
            );

            return;
        }

        $member->scimId = $remoteId;
        $member->scimSyncedAt = new DateTimeImmutable();
        $this->entityManager->flush();

        $this->logger->info(
            'SCIM user {lidnr} is in sync with remote id {remoteId}.',
            [
                'lidnr' => $lidnr,
                'remoteId' => $remoteId,
            ],
        );

        // The group resync closes the repair loop: a group deferred while the member had no id
        // is synced after this push. When the push left the id as it was, no group was waiting
        // on it, and resyncing anyway would re-push every group of every member on the nightly
        // sweep.
        if ($previousScimId === $remoteId) {
            return;
        }

        $this->resyncGroupMemberships($lidnr);
    }

    /**
     * Pushes the account, updating the object with the stored SCIM id or creating it when there
     * is no id yet. A stored id whose remote object is gone is cleared, and the create adopts
     * whatever object the source still manages for this user name.
     */
    private function push(
        Member $member,
        ScimUser $scimUser,
    ): ?string {
        if (null !== $member->scimId) {
            try {
                return $this->client->updateUser(
                    $member->scimId,
                    $scimUser,
                )->remoteId;
            } catch (ScimNotFoundException) {
                // The remote object is gone; the stored id is stale. Clear it, and the create
                // below adopts whatever object the source still manages for this user name.
                $member->scimId = null;
                $this->entityManager->flush();
            }
        }

        return $this->client->createUser($scimUser)->remoteId;
    }

    /**
     * With the account synced, the member's groups are synced again: a group push could not
     * include the member until this SCIM id existed. The dispatcher lists every group the
     * member's memberships reach, derived and custom, with the groups they compose.
     */
    private function resyncGroupMemberships(int $lidnr): void
    {
        foreach ($this->scimSync->refsForMember($lidnr) as $sourceKey) {
            $this->messageBus->dispatch(new SyncGroupMessage($sourceKey));
        }
    }
}
