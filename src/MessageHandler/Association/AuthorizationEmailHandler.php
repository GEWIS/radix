<?php

declare(strict_types=1);

namespace App\MessageHandler\Association;

use App\Entity\Association\Authorization;
use App\Entity\Association\Member;
use App\Entity\Register\Enums\MeetingTypes;
use App\Message\Association\AuthorizationCreatedEmail;
use App\Message\Association\AuthorizationRevokedEmail;
use App\Repository\Association\AuthorizationRepository;
use App\Repository\Association\MeetingRepository;
use NumberFormatter;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

use function sprintf;

/**
 * Sends the GMM authorization mails. Outgoing mail is always English, so the ordinal meeting number is formatted with
 * a fixed English locale.
 */
class AuthorizationEmailHandler
{
    public function __construct(
        private readonly MailerInterface $mailer,
        private readonly AuthorizationRepository $authorizationRepository,
        private readonly MeetingRepository $meetingRepository,
    ) {
    }

    #[AsMessageHandler]
    public function handleCreated(AuthorizationCreatedEmail $message): void
    {
        $authorization = $this->authorizationRepository->find($message->authorizationId);

        if (null === $authorization) {
            return;
        }

        $context = $this->context($authorization);

        $granteeEmail = $authorization->recipient->email;
        if (null !== $granteeEmail) {
            $this->mailer->send(
                new TemplatedEmail()
                ->to($granteeEmail)
                ->subject(sprintf(
                    'GMM authorisation from %s',
                    $authorization->authorizer->getFullName(),
                ))
                ->htmlTemplate('emails/decision/authorisation-grantee.html.twig')
                ->context($context),
            );
        }

        $grantorEmail = $authorization->authorizer->email;
        if (null === $grantorEmail) {
            return;
        }

        $this->mailer->send(
            new TemplatedEmail()
            ->to($grantorEmail)
            ->subject(sprintf(
                'GMM authorisation for %s',
                $authorization->recipient->getFullName(),
            ))
            ->htmlTemplate('emails/decision/authorisation-grantor.html.twig')
            ->context($context),
        );
    }

    #[AsMessageHandler]
    public function handleRevoked(AuthorizationRevokedEmail $message): void
    {
        $authorization = $this->authorizationRepository->find($message->authorizationId);

        if (null === $authorization) {
            return;
        }

        $granteeEmail = $authorization->recipient->email;
        if (null === $granteeEmail) {
            return;
        }

        $this->mailer->send(
            new TemplatedEmail()
            ->to($granteeEmail)
            ->subject(sprintf(
                'GMM authorisation from %s revoked',
                $authorization->authorizer->getFullName(),
            ))
            ->htmlTemplate('emails/decision/authorisation-revoked.html.twig')
            ->context($this->context($authorization)),
        );
    }

    /**
     * @return array{grantor: Member, grantee: Member, meetingNumber: string, meetingDate: string}
     */
    private function context(Authorization $authorization): array
    {
        $meeting = $this->meetingRepository->findMeeting(
            MeetingTypes::ALV,
            $authorization->meetingNumber,
        );

        $formatter = new NumberFormatter(
            'en_GB',
            NumberFormatter::ORDINAL,
        );

        $meetingDate = '';
        if (null !== $meeting) {
            $meetingDate = $meeting->date->format('F j, Y');
        }

        return [
            'grantor' => $authorization->authorizer,
            'grantee' => $authorization->recipient,
            'meetingNumber' => (string) $formatter->format($authorization->meetingNumber),
            'meetingDate' => $meetingDate,
        ];
    }
}
