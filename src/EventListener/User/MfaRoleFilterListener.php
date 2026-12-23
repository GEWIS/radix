<?php

declare(strict_types=1);

namespace App\EventListener\User;

use App\Entity\Application\Enums\AlertTypes;
use App\Entity\User\User;
use App\Security\User\Firewall;
use App\Security\User\MfaRequirement;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;
use Symfony\Contracts\Translation\TranslatorInterface;

use function array_diff;
use function method_exists;

/**
 * Removes the administration, board and register roles from an OIDC login that does not prove MFA.
 *
 * Authentik is where a protected member enrols and proves a second factor. If a provider returns a token without the
 * proof, withholding the roles in the token is the last line of defence: every role voter and access rule reads the
 * token, not the user entity. Symfony carries a previous MFA proof across a same-user re-authentication, so a login
 * inside Authentik's MFA validation window keeps the roles even when the provider skips the MFA stage.
 */
#[AsEventListener(
    event: LoginSuccessEvent::class,
    priority: -32,
)]
#[AsEventListener(
    event: RequestEvent::class,
    method: 'onRequest',
    after: 'security.firewall',
)]
final readonly class MfaRoleFilterListener
{
    public function __construct(
        private MfaRequirement $mfaRequirement,
        private TokenStorageInterface $tokenStorage,
        private TranslatorInterface $translator,
    ) {
    }

    public function __invoke(LoginSuccessEvent $event): void
    {
        if (null === Firewall::tryFrom($event->getFirewallName())) {
            return;
        }

        $passport = $event->getPassport();
        if (
            null === $passport->getAttribute('oidc_token_data')
            || $this->mfaRequirement->isSatisfiedBy($passport)
            || $this->mfaRequirement->isSatisfiedByToken($event->getAuthenticatedToken())
            || !$this->mfaRequirement->isRequiredFor($event->getUser())
        ) {
            return;
        }

        $token = $this->tokenStorage->getToken() ?? $event->getAuthenticatedToken();
        $this->filter(
            $token,
            $event->getUser(),
            $event->getFirewallName(),
            $event->getRequest(),
        );
    }

    public function onRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $token = $this->tokenStorage->getToken();
        if (
            null === $token
            || !$token->hasAttribute('oidc_id_token')
            || $this->mfaRequirement->isSatisfiedByToken($token)
        ) {
            return;
        }

        $user = $token->getUser();
        if (
            !$user instanceof User
            || !method_exists(
                $token,
                'getFirewallName',
            )
            || null === $firewall = Firewall::tryFrom($token->getFirewallName())
        ) {
            return;
        }

        if (!$this->mfaRequirement->isRequiredFor($user)) {
            return;
        }

        $this->filter(
            $token,
            $user,
            $firewall->value,
            $event->getRequest(),
        );
    }

    private function filter(
        TokenInterface $token,
        UserInterface $user,
        string $firewallName,
        Request $request,
    ): void {
        $roles = $this->mfaRequirement->withoutProtectedRoles($token->getRoleNames());
        if (
            [] === array_diff(
                $token->getRoleNames(),
                $roles,
            )
        ) {
            return;
        }

        $filtered = new PostAuthenticationToken(
            $user,
            $firewallName,
            $roles,
        );
        $filtered->setAttributes($token->getAttributes());
        if (
            method_exists(
                $token,
                'getAuthenticationProofs',
            )
        ) {
            $filtered->setAuthenticationProofs($token->getAuthenticationProofs());
        }

        $this->tokenStorage->setToken($filtered);

        if (!$request->hasSession()) {
            return;
        }

        $session = $request->getSession();
        if (!($session instanceof FlashBagAwareSessionInterface)) {
            return;
        }

        $session->getFlashBag()->add(
            AlertTypes::Warning->value,
            $this->translator->trans(
                'Multi-factor authentication is required for your role. Enable it in your GEWIS account and sign in again.', // phpcs:ignore Generic.Files.LineLength.TooLong -- user-visible strings should not be split
            ),
        );
    }
}
