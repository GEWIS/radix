<?php

declare(strict_types=1);

namespace App\MessageHandler\Database;

use App\Entity\Application\Enums\Languages;
use App\Entity\Database\ProspectiveMember;
use App\Message\Database\RegistrationUpdateEmail;
use App\Repository\Database\MemberRepository;
use App\Repository\Database\ProspectiveMemberRepository;
use App\Service\Application\Email as EmailService;
use App\Service\Database\ActionLinkService;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Mime\Address;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Sends the registration update to the (prospective) member and to the secretary. Runs in a worker; the mail is
 * always English, so nothing here reads a locale.
 */
#[AsMessageHandler]
class RegistrationUpdateEmailHandler
{
    public function __construct(
        private readonly MemberRepository $memberRepository,
        private readonly ProspectiveMemberRepository $prospectiveMemberRepository,
        private readonly EmailService $emailService,
        private readonly ActionLinkService $actionLinkService,
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly string $mailToSubscriptionAddress,
        private readonly string $mailToSubscriptionName,
    ) {
    }

    public function __invoke(RegistrationUpdateEmail $message): void
    {
        $type = $message->getType();
        $member = $type->isAboutMember()
            ? $this->memberRepository->findSimple($message->getLidnr())
            : $this->prospectiveMemberRepository->find($message->getLidnr());

        // Gone between dispatch and handling: a lapsed registration cleaned up, or a member removed again.
        if (null === $member) {
            return;
        }

        $recipientEmail = $member->email;

        if (null === $recipientEmail) {
            return;
        }

        // The templates need a name, the assigned number, a link back into an unfinished checkout, and a password
        // reset route: a confirmed member has no account until they set a password.
        $paymentLink = $member instanceof ProspectiveMember
            ? $member->getPaymentLink()
            : null;
        $context = [
            'member' => $member,
            'firstName' => $member->firstName,
            'lidnr' => $member->lidnr,
            // Only a hash is stored, so a new token is generated here and the previous link is invalidated.
            'restartUrl' => null === $paymentLink
                ? null
                : $this->urlGenerator->generate(
                    'join_checkout_restart',
                    [
                        '_locale' => Languages::English->getLangParam(),
                        'token' => $this->actionLinkService->reissue($paymentLink),
                    ],
                    UrlGeneratorInterface::ABSOLUTE_URL,
                ),
            'passwordResetUrl' => $this->urlGenerator->generate(
                'user_forgot_password',
                [],
                UrlGeneratorInterface::ABSOLUTE_URL,
            ),
        ];

        $secretary = new Address(
            $this->mailToSubscriptionAddress,
            $this->mailToSubscriptionName,
        );

        // Always try to send the e-mail to the prospective member before sending to the secretary. The secretary can
        // look in the database, the prospective member cannot.
        $this->emailService->send(
            new Address(
                $recipientEmail,
                $member->getFullName(),
            ),
            $type->subject(),
            $type->template(),
            $context,
            $secretary,
        );

        $this->emailService->send(
            $secretary,
            $type->secretarySubject($member->getFullName()),
            $type->template(),
            $context,
            $secretary,
        );
    }
}
