<?php

declare(strict_types=1);

namespace App\MessageHandler\User;

use App\Entity\Association\Member;
use App\Entity\User\Enums\SecurityEventType;
use App\Entity\User\Enums\UserTypes;
use App\Entity\User\PasswordReset;
use App\Message\User\PasswordResetRequestEmail;
use App\Repository\Association\MemberRepository;
use App\Repository\User\CompanyUserRepository;
use App\Repository\User\PasswordResetRepository;
use App\Service\User\SecurityEventLogger;
use App\Util\Application\SplitToken;
use DateInterval;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

use function assert;

#[AsMessageHandler]
class PasswordResetRequestEmailHandler
{
    // 16 random bytes => 32 hex chars; matches the `[0-9a-f]{32}` route requirement.
    private const int SELECTOR_BYTES = 16;

    // 32 random bytes => 64 hex chars; matches the `[0-9a-f]{64}` route requirement.
    private const int VERIFIER_BYTES = 32;
    private const int EXPIRATION_SECONDS = 60 * 15;
    private const int ACTIVE_TOKEN_REUSE_GRACE_SECONDS = 60;

    public function __construct(
        private readonly MailerInterface $mailer,
        private readonly MemberRepository $memberRepository,
        private readonly CompanyUserRepository $companyUserRepository,
        private readonly PasswordResetRepository $passwordResetRepository,
        #[Autowire(service: 'doctrine.orm.application_entity_manager')]
        private readonly EntityManagerInterface $entityManager,
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly SecurityEventLogger $securityEvents,
    ) {
    }

    public function __invoke(PasswordResetRequestEmail $message): void
    {
        $existingReset = null;
        $member = null;
        $companyUser = null;

        if (UserTypes::User === $message->getUserType()) {
            $membershipNumber = $message->getMembershipNumber();
            assert(null !== $membershipNumber);

            // Look up the Member directly: a User row need not exist yet; it is created on confirmation
            // (first-time activation flow for members projected from the register).
            $member = $this->memberRepository->findForReset(
                $message->getEmail(),
                $membershipNumber,
            );

            if (null !== $member) {
                $existingReset = $this->passwordResetRepository->findForMember($member);
            }
        } else {
            $companyUser = $this->companyUserRepository->loadUserByIdentifier($message->getEmail());

            if (null !== $companyUser) {
                $existingReset = $this->passwordResetRepository->findForCompanyUser($companyUser);
            }
        }

        // A still-valid token with more than the grace period left is not replaced or resent: only the hash is
        // stored, so the same email cannot be rebuilt. Deliberate tradeoff: callers see the success flash
        // regardless, and the previously-mailed link remains usable.
        if (
            null !== $existingReset
            && !$existingReset->isExpired()
        ) {
            $minimumLifetime = new DateTimeImmutable('now')
                ->add(new DateInterval('PT' . self::ACTIVE_TOKEN_REUSE_GRACE_SECONDS . 'S'));

            if ($existingReset->expiresAt > $minimumLifetime) {
                return;
            }
        }

        if (
            null === $member
            && null === $companyUser
        ) {
            // No subject found. Stay silent so the response does not reveal whether the email/lidnr exists; the
            // controller's flash already shows the generic "if there is an account..." message.
            return;
        }

        // Recorded here rather than in the controller: the request gets the same response whether the account
        // exists or not, and recording the entered address would keep addresses of people who are not members.
        // The row has no address because a worker has no request to read one from.
        $this->securityEvents->record(
            SecurityEventType::PasswordResetRequested,
            $member instanceof Member
                ? (string) $member->lidnr
                : $companyUser->getUserIdentifier(),
            $member instanceof Member ? 'main' : 'company',
        );

        $split = SplitToken::generate(
            self::SELECTOR_BYTES,
            self::VERIFIER_BYTES,
            PasswordReset::HASH_ALGO,
        );

        $expiresAt = new DateTimeImmutable('now')
            ->add(new DateInterval('PT' . self::EXPIRATION_SECONDS . 'S'));

        $passwordReset = new PasswordReset(
            $expiresAt,
            $split['selector'],
            $split['hashedToken'],
            $member,
            $companyUser,
        );

        $this->entityManager->persist($passwordReset);
        $this->entityManager->flush();

        $token = $split['token'];
        $routeName = $member instanceof Member
            ? 'user_password_reset_claim'
            : 'company_user_password_reset_claim';
        $resetUrl = $this->urlGenerator->generate(
            $routeName,
            ['token' => $token],
            UrlGeneratorInterface::ABSOLUTE_URL,
        );

        if ($member instanceof Member) {
            $recipientEmail = $member->email;
            $fullName = $member->getFullName();
        } else {
            $recipientEmail = $companyUser->email;
            $fullName = $companyUser->name;
        }

        assert(null !== $recipientEmail);

        $this->mailer->send(
            new TemplatedEmail()
            ->to($recipientEmail)
            ->subject('Your password reset request')
            ->htmlTemplate('emails/user/password-reset.html.twig')
            ->context([
                'resetUrl' => $resetUrl,
                'fullName' => $fullName,
            ]),
        );
    }
}
