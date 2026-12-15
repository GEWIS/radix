<?php

declare(strict_types=1);

namespace App\Service\Association;

use App\Entity\Association\Authorization;
use App\Entity\Association\Meeting;
use App\Entity\Association\Member;
use App\Entity\Register\Enums\MembershipTypes;
use App\Message\Association\AuthorizationCreatedEmail;
use App\Message\Association\AuthorizationRevokedEmail;
use App\Repository\Association\AuthorizationRepository;
use App\Repository\Association\MeetingRepository;
use App\Repository\Association\MemberRepository;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use RuntimeException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

use function count;

/**
 * GMM proxy authorizations: a member authorizes another member to vote on their behalf during the next GMM. The old
 * rules carry over: one active authorization per member, no self-authorization, recipients must be votable members,
 * and a member can represent at most two others.
 */
final readonly class AuthorizationService
{
    public const int MAX_RECEIVED = 2;

    public function __construct(
        #[Autowire(service: 'doctrine.orm.application_entity_manager')]
        private EntityManagerInterface $entityManager,
        private AuthorizationRepository $authorizationRepository,
        private MemberRepository $memberRepository,
        private MeetingRepository $meetingRepository,
        private MessageBusInterface $messageBus,
        private TranslatorInterface $translator,
    ) {
    }

    /**
     * The upcoming GMMs an authorization can be granted for, soonest first.
     *
     * @return Meeting[]
     */
    public function getUpcomingALVs(): array
    {
        return $this->meetingRepository->findUpcomingALVs();
    }

    public function getCurrentAuthorization(
        Member $authorizer,
        Meeting $meeting,
    ): ?Authorization {
        return $this->authorizationRepository->findUserAuthorization(
            $meeting->number,
            $authorizer,
        );
    }

    /**
     * @throws RuntimeException when the recipient cannot receive the authorization.
     */
    public function authorize(
        Member $authorizer,
        int $recipientLidnr,
        Meeting $meeting,
    ): Authorization {
        $existing = $this->getCurrentAuthorization(
            $authorizer,
            $meeting,
        );

        if (null !== $existing) {
            return $existing;
        }

        $recipient = $this->memberRepository->find($recipientLidnr);

        if (
            null === $recipient
            || true === $recipient->deleted
            || $recipient->isExpired()
            || MembershipTypes::Graduate === $recipient->type
        ) {
            throw new RuntimeException(
                $this->translator->trans('This member cannot receive authorizations.'),
            );
        }

        if ($recipient->lidnr === $authorizer->lidnr) {
            throw new RuntimeException(
                $this->translator->trans('You cannot authorize yourself.'),
            );
        }

        $received = count($this->authorizationRepository->findRecipientAuthorization(
            $meeting->number,
            $recipient,
        ));

        if ($received >= self::MAX_RECEIVED) {
            throw new RuntimeException(
                $this->translator->trans('This member already represents the maximum number of other members.'),
            );
        }

        $authorization = new Authorization();
        $authorization->authorizer = $authorizer;
        $authorization->recipient = $recipient;
        $authorization->meetingNumber = $meeting->number;
        $authorization->createdAt = new DateTimeImmutable();

        $this->entityManager->persist($authorization);
        $this->entityManager->flush();

        $this->messageBus->dispatch(new AuthorizationCreatedEmail((int) $authorization->id));

        return $authorization;
    }

    public function revoke(
        Authorization $authorization,
        Member $authorizer,
    ): void {
        if (
            $authorization->authorizer->lidnr !== $authorizer->lidnr
            || null !== $authorization->revokedAt
        ) {
            return;
        }

        $authorization->revokedAt = new DateTimeImmutable();
        $this->entityManager->flush();

        $this->messageBus->dispatch(new AuthorizationRevokedEmail((int) $authorization->id));
    }
}
