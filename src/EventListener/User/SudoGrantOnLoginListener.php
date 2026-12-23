<?php

declare(strict_types=1);

namespace App\EventListener\User;

use App\Entity\User\Enums\SecurityEventType;
use App\Security\User\Firewall;
use App\Security\User\MfaRequirement;
use App\Security\User\SudoMode;
use App\Security\User\SudoReAuthenticationEntryPoint;
use App\Service\User\SecurityEventLogger;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;

use function is_int;

/**
 * Grants sudo when an OIDC login proves the account just now, so a sign-in that completed a moment ago is not asked
 * for again. SUDO step-up uses the same path: the entry point starts a forced OIDC authentication and this listener
 * only grants the mode when the returned ID token carries a fresh `auth_time`.
 *
 * The grant is also withheld from protected accounts without an MFA proof in the ID token or in the carried session
 * proofs. Authentik enforces MFA for those accounts; the check keeps a misconfigured provider from granting SUDO on a
 * single factor.
 *
 * Priority -64 runs after the session strategy has migrated the session the grant is written to.
 */
#[AsEventListener(
    event: LoginSuccessEvent::class,
    priority: -64,
)]
final class SudoGrantOnLoginListener
{
    public function __construct(
        private readonly SudoMode $sudoMode,
        private readonly MfaRequirement $mfaRequirement,
        private readonly SecurityEventLogger $securityEvents,
        private readonly ClockInterface $clock,
        #[Autowire(param: 'app.sudo_reauthentication_max_age')]
        private readonly int $maxAgeSeconds,
    ) {
    }

    public function __invoke(LoginSuccessEvent $event): void
    {
        // The API firewall is stateless, so there is no session to write a grant to.
        if (null === Firewall::tryFrom($event->getFirewallName())) {
            return;
        }

        $passport = $event->getPassport();
        if (null === $passport->getAttribute('oidc_token_data')) {
            return;
        }

        $mfa = $this->mfaRequirement->isSatisfiedBy($passport)
            || $this->mfaRequirement->isSatisfiedByToken($event->getAuthenticatedToken());
        $authTime = $passport->getAttribute('oidc_auth_time');
        $now = $this->clock->now()->getTimestamp();
        $fresh = is_int($authTime)
            && $authTime <= $now + 60
            && $now - $authTime <= $this->maxAgeSeconds;
        $request = $event->getRequest();
        $pending = $request->hasSession()
            && $request->getSession()->has(SudoReAuthenticationEntryPoint::SESSION_KEY);

        if (!$fresh) {
            $this->refuseIfPending(
                $pending,
                'stale_authentication',
                $event,
            );

            return;
        }

        if (
            $this->mfaRequirement->isRequiredFor($event->getUser())
            && !$mfa
        ) {
            $this->refuseIfPending(
                $pending,
                'mfa_required',
                $event,
            );

            return;
        }

        $this->sudoMode->grant();
        $this->securityEvents->record(
            SecurityEventType::SudoGranted,
            $event->getUser()->getUserIdentifier(),
            $event->getFirewallName(),
            ['mfa' => $mfa],
            $request,
        );
    }

    private function refuseIfPending(
        bool $pending,
        string $reason,
        LoginSuccessEvent $event,
    ): void {
        if (!$pending) {
            return;
        }

        $this->securityEvents->record(
            SecurityEventType::SudoRefused,
            $event->getUser()->getUserIdentifier(),
            $event->getFirewallName(),
            ['reason' => $reason],
            $event->getRequest(),
        );
    }
}
