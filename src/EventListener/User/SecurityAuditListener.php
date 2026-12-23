<?php

declare(strict_types=1);

namespace App\EventListener\User;

use App\Entity\User\Enums\SecurityEventType;
use App\Service\User\SecurityEventLogger;
use Symfony\Bundle\SecurityBundle\Security\FirewallMap;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\SwitchUserToken;
use Symfony\Component\Security\Core\Exception\AccountStatusException;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Event\LoginFailureEvent;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;
use Symfony\Component\Security\Http\Event\LogoutEvent;
use Symfony\Component\Security\Http\Event\SwitchUserEvent;
use Symfony\Component\Security\Http\Event\TokenDeauthenticatedEvent;
use Throwable;

use function in_array;
use function is_array;
use function strrchr;
use function substr;

/**
 * Records what the firewalls do: who signed in, who did not, who signed out, and who impersonated another account.
 *
 * It listens rather than editing the authenticators, because the same events happen through several authenticators,
 * and a listener covers all of them.
 */
final readonly class SecurityAuditListener
{
    public function __construct(
        private SecurityEventLogger $securityEvents,
        private TokenStorageInterface $tokenStorage,
        #[Autowire(service: 'security.firewall.map')]
        private FirewallMap $firewallMap,
    ) {
    }

    #[AsEventListener(event: LoginSuccessEvent::class)]
    public function onLoginSuccess(LoginSuccessEvent $event): void
    {
        $amr = $event->getPassport()->getAttribute('oidc_amr');

        $this->securityEvents->record(
            SecurityEventType::SignInSucceeded,
            $event->getUser()->getUserIdentifier(),
            $event->getFirewallName(),
            [
                'mfa' => is_array($amr) && in_array(
                    'mfa',
                    $amr,
                    true,
                ),
            ],
            $event->getRequest(),
        );
    }

    #[AsEventListener(event: LoginFailureEvent::class)]
    public function onLoginFailure(LoginFailureEvent $event): void
    {
        $exception = $event->getException();
        $unknownAccount = self::isUnknownAccount($exception);

        $this->securityEvents->record(
            self::failureType($exception),
            // Never the identifier that was typed when no account exists for it: an attacker trying a list of
            // addresses would otherwise write that list into the database, and an address belonging to no account
            // is not kept.
            $unknownAccount ? null : self::attemptedIdentifier($event),
            $event->getFirewallName(),
            [
                'reason' => self::reason($exception),
                'unknownAccount' => $unknownAccount,
            ],
            $event->getRequest(),
        );
    }

    #[AsEventListener(event: LogoutEvent::class)]
    public function onLogout(LogoutEvent $event): void
    {
        $token = $event->getToken();

        if (null === $token) {
            return;
        }

        $this->securityEvents->record(
            SecurityEventType::SignedOut,
            $token->getUserIdentifier(),
            $this->firewallFor($event->getRequest()),
            [],
            $event->getRequest(),
        );
    }

    /**
     * Both ends of an impersonation are recorded against the member being impersonated rather than the administrator
     * doing it: the action was performed on the member's account and has to appear in their history. The
     * administrator is named as the actor, which {@see SecurityEventLogger} resolves from the token on its own.
     */
    #[AsEventListener(event: SwitchUserEvent::class)]
    public function onSwitchUser(SwitchUserEvent $event): void
    {
        // Symfony passes this listener the freshly built `SwitchUserToken` when an impersonation starts, and the
        // original token that is about to replace it when one ends. Which of the two it is, is the only reliable
        // signal for the direction; the request parameter is named per firewall and does not identify the
        // direction on its own.
        $starting = $event->getToken() instanceof SwitchUserToken;

        $this->securityEvents->record(
            $starting
                ? SecurityEventType::ImpersonationStarted
                : SecurityEventType::ImpersonationStopped,
            $starting
                ? $event->getTargetUser()->getUserIdentifier()
                : ($this->impersonatedIdentifier() ?? $event->getTargetUser()->getUserIdentifier()),
            $this->firewallFor($event->getRequest()),
            [],
            $event->getRequest(),
        );
    }

    /**
     * A session ended by the refresh-time user checker, or by a change to the user, is recorded here.
     * Neither is a logout: the token is discarded while the request continues anonymously, so the logout event never
     * fires, and the reason is the exception from the checker or the free-form reason the firewall attached.
     */
    #[AsEventListener(event: TokenDeauthenticatedEvent::class)]
    public function onTokenDeauthenticated(TokenDeauthenticatedEvent $event): void
    {
        $exception = $event->getException();

        $this->securityEvents->record(
            SecurityEventType::ReloginForced,
            $event->getOriginalToken()->getUserIdentifier(),
            $this->firewallFor($event->getRequest()),
            [
                'reason' => null !== $exception
                    ? self::reason($exception)
                    : ($event->getReason() ?? 'The user was refreshed and no longer matches the session'),
            ],
            $event->getRequest(),
        );
    }

    /**
     * Who is currently being impersonated, read while the impersonation is still active. The event that ends one
     * carries the administrator it returns to, not the member it leaves.
     */
    private function impersonatedIdentifier(): ?string
    {
        $token = $this->tokenStorage->getToken();

        return $token instanceof SwitchUserToken
            ? $token->getUserIdentifier()
            : null;
    }

    private function firewallFor(Request $request): ?string
    {
        return $this->firewallMap->getFirewallConfig($request)?->getName();
    }

    private static function failureType(AuthenticationException $exception): SecurityEventType
    {
        return match (true) {
            // Everything the `UserChecker` refuses arrives as one of these: a deleted member, an expired membership,
            // the site closed to all but administrators.
            $exception instanceof AccountStatusException => SecurityEventType::SignInRefused,
            default => SecurityEventType::SignInFailed,
        };
    }

    /**
     * An attempt for an account that does not exist is reported as a failed authentication: `hide_user_not_found`
     * is on, so the difference only survives as the wrapped exception.
     */
    private static function isUnknownAccount(?Throwable $exception): bool
    {
        while (null !== $exception) {
            if ($exception instanceof UserNotFoundException) {
                return true;
            }

            $exception = $exception->getPrevious();
        }

        return false;
    }

    private static function attemptedIdentifier(LoginFailureEvent $event): ?string
    {
        $passport = $event->getPassport();

        if (
            null === $passport
            || !$passport->hasBadge(UserBadge::class)
        ) {
            return null;
        }

        $badge = $passport->getBadge(UserBadge::class);

        return $badge instanceof UserBadge
            ? $badge->getUserIdentifier()
            : null;
    }

    /**
     * The class of the failure rather than its message: the messages are translated, and several of them are
     * deliberately the same sentence so that sign-in reveals nothing.
     */
    private static function reason(AuthenticationException $exception): string
    {
        $class = $exception::class;
        $short = strrchr(
            $class,
            '\\',
        );

        return false === $short
            ? $class
            : substr(
                $short,
                1,
            );
    }
}
