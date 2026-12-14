<?php

declare(strict_types=1);

namespace App\EventListener\User;

use App\Entity\User\Enums\SecurityEventType;
use App\Entity\User\Session;
use App\Repository\User\SessionRepository;
use App\Security\User\CredentialsSignature;
use App\Security\User\Firewall;
use App\Security\User\HandlerRegistry;
use App\Security\User\UserAgentParser;
use App\Service\User\KnownDeviceRegistry;
use App\Service\User\SecurityEventLogger;
use App\Service\User\SessionEnd;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Bundle\SecurityBundle\Security\FirewallMap;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\SwitchUserToken;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * For every authenticated request:
 *  1. If the remember-me cookie is missing OR references a series not on file, force a logout (`managed_sessions` row
 *     removed if present, PHP session invalidated, redirect to log in). Our policy is that a remember-me cookie is
 *     always issued at login, so absence is anomalous and warrants a hard reset rather than silent recovery. Otherwise,
 *     a stolen PHP session cookie could self-upgrade to a persistent remember-me cookie.
 *  2. Otherwise (cookie present + row found) rebind `phpSessionId` if the stored value differs from the current
 *     request's session ID (happens for example when the SessionAuthenticationStrategy migrates the ID after
 *     rememberme-resumed login), and bump `lastUsedAt` (throttled), so the security UI's "Last seen" column tracks real
 *     activity rather than just cookie rotations.
 *
 * Unauthenticated and mid-2FA requests are ignored: scheb's `TwoFactorToken` does not grant
 * `IS_AUTHENTICATED_REMEMBERED`, and the remember-me cookie is not issued until 2FA completes.
 *
 * The lookup pivot here is the cookie's **series**, not the PHP session ID. Series is the authoritative identifier (it
 * does not change across token rotations or session migrations), whereas `phpSessionId` is only the pointer kept so
 * "log out this device" can destroy the matching Valkey entry directly.
 *
 * Every session termination in this listener is recorded through {@see \App\Service\User\SecurityEventLogger}, so
 * the reason can be found later without the member having to supply an exact time.
 */
#[AsEventListener(event: RequestEvent::class)]
final class StaleSessionGuardListener
{
    public function __construct(
        private readonly SessionRepository $repository,
        private readonly HandlerRegistry $registry,
        #[Autowire(service: 'doctrine.orm.application_entity_manager')]
        private readonly EntityManagerInterface $entityManager,
        private readonly Security $security,
        #[Autowire(service: 'security.firewall.map')]
        private readonly FirewallMap $firewallMap,
        private readonly UserAgentParser $userAgentParser,
        private readonly TokenStorageInterface $tokenStorage,
        private readonly KnownDeviceRegistry $knownDevices,
        private readonly CredentialsSignature $credentials,
        private readonly SecurityEventLogger $securityEvents,
        private readonly SessionEnd $sessionEnd,
        #[Autowire(param: 'app.session_last_used_threshold')]
        private readonly int $lastUsedThreshold,
    ) {
    }

    public function __invoke(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        if (!$this->security->isGranted('IS_AUTHENTICATED_REMEMBERED')) {
            return;
        }

        $request = $event->getRequest();
        if (!$request->hasPreviousSession()) {
            return;
        }

        $phpSessionId = $request->getSession()->getId();
        if ('' === $phpSessionId) {
            return;
        }

        $firewall = $this->firewallMap->getFirewallConfig($request)?->getName();
        if (null === $firewall) {
            return;
        }

        $handler = $this->registry->get($firewall);
        if (null === $handler) {
            return;
        }

        $series = $handler->getSeriesFromCookie($request);

        if (null === $series) {
            $orphan = $this->repository->findOneByPhpSessionId($phpSessionId);

            $this->endSession(
                $event,
                $firewall,
                SecurityEventType::SessionEndedWithoutCookie,
                $orphan->userIdentifier ?? $this->signedInUser()?->getUserIdentifier(),
                ['managedSessionFound' => null !== $orphan],
                $orphan,
            );

            return;
        }

        $managedSession = $this->repository->findOneBySeries($series);

        if (null === $managedSession) {
            $this->endSession(
                $event,
                $firewall,
                SecurityEventType::SessionEndedUnknownSeries,
                $this->signedInUser()?->getUserIdentifier(),
                ['series' => $series],
            );

            return;
        }

        // Cross-firewall token replay (a cookie from one firewall on another firewall's URL): refuse the request,
        // but leave the data alone and let it fall through unauthenticated.
        if ($managedSession->firewallName !== $firewall) {
            $this->securityEvents->record(
                SecurityEventType::CrossFirewallTokenRejected,
                $managedSession->userIdentifier,
                $firewall,
                [
                    'series' => $series,
                    'storedFirewall' => $managedSession->firewallName,
                ],
                $request,
            );

            return;
        }

        // The remember-me handler makes the same comparison, but only on a request that sends it the cookie, which a
        // device with a live PHP session never makes: Valkey extends that session's expiration on every request, so
        // without this a password reset would leave the user it was meant to sign out still signed in.
        $user = $this->signedInUser();
        if (
            null !== $user
            && !$this->credentials->matches(
                $managedSession->signaturePropertiesHash,
                $user,
            )
        ) {
            $this->endSession(
                $event,
                $firewall,
                SecurityEventType::SessionEndedCredentialsChanged,
                $managedSession->userIdentifier,
                ['series' => $series],
                $managedSession,
            );

            return;
        }

        // Fingerprint check: compare the current request's browser and OS family (names without the version) against
        // what was stored at login. Versions are ignored so legitimate updates (Firefox 124 to 140) do not end the
        // session; a mismatch on either side suggests the cookie pair was replayed from a different device.
        $currentMeta = $this->userAgentParser->parseRequest($request);
        $storedBrowser = UserAgentParser::family($managedSession->browser);
        $currentBrowser = UserAgentParser::family($currentMeta['browser']);
        $storedOs = UserAgentParser::family($managedSession->operatingSystem);
        $currentOs = UserAgentParser::family($currentMeta['operatingSystem']);

        $browserMismatch = null !== $storedBrowser && null !== $currentBrowser && $storedBrowser !== $currentBrowser;
        $osMismatch = null !== $storedOs && null !== $currentOs && $storedOs !== $currentOs;

        if (
            $browserMismatch
            || $osMismatch
        ) {
            $this->endSession(
                $event,
                $firewall,
                SecurityEventType::SessionEndedDeviceChanged,
                $managedSession->userIdentifier,
                [
                    'series' => $series,
                    'storedBrowser' => $managedSession->browser,
                    'currentBrowser' => $currentMeta['browser'],
                    'storedOperatingSystem' => $managedSession->operatingSystem,
                    'currentOperatingSystem' => $currentMeta['operatingSystem'],
                ],
                $managedSession,
            );

            return;
        }

        $changed = false;

        // Rebind phpSessionId if it differs (Symfony's session migration on a rememberme-resumed login changes the ID
        // between createSession and the next request).
        if ($managedSession->phpSessionId !== $phpSessionId) {
            $managedSession->phpSessionId = $phpSessionId;
            $changed = true;
        }

        // Throttled lastUsedAt bump so the security UI's "Last seen" reflects real activity rather than only token
        // rotations.
        $now = new DateTimeImmutable();
        $staleAfter = $now->modify('-' . $this->lastUsedThreshold . ' seconds');
        $throttleElapsed = $managedSession->lastUsedAt < $staleAfter;
        if ($throttleElapsed) {
            $managedSession->lastUsedAt = $now;
            $changed = true;
        }

        if ($changed) {
            $this->entityManager->flush();
        }

        if (!$throttleElapsed) {
            return;
        }

        // Activity on a device the member signed in from months ago still justifies keeping it recognised, and this
        // is the only place that activity is visible. Behind the same throttle as the bump above, so it costs one
        // lookup per window of activity.
        $this->knownDevices->refresh(
            $managedSession->userIdentifier,
            $firewall,
            $request,
        );
    }

    /**
     * The account the row was stamped for, which while impersonating is the administrator rather than the member
     * they are looking at. Comparing the member's credentials against the administrator's row is a mismatch every
     * time and would tear the session down, so the original token is resolved.
     */
    private function signedInUser(): ?UserInterface
    {
        $token = $this->tokenStorage->getToken();

        while ($token instanceof SwitchUserToken) {
            $token = $token->getOriginalToken();
        }

        return $token?->getUser();
    }

    /**
     * Records why the session ends, drops the managed-session row when there is one, and tears the session down.
     * The cross-firewall case does not reach this method: the rejection is recorded and the request is left to
     * fall through unauthenticated.
     *
     * @param array<string, scalar|null> $context
     */
    private function endSession(
        RequestEvent $event,
        string $firewall,
        SecurityEventType $type,
        ?string $userIdentifier,
        array $context,
        ?Session $managedSession = null,
    ): void {
        $this->securityEvents->record(
            $type,
            $userIdentifier,
            $firewall,
            $context,
            $event->getRequest(),
        );

        if (null !== $managedSession) {
            $this->entityManager->remove($managedSession);
            $this->entityManager->flush();
        }

        $this->forceLogout(
            $firewall,
            $event,
        );
    }

    private function forceLogout(
        string $firewall,
        RequestEvent $event,
    ): void {
        $this->sessionEnd->end(
            $event,
            Firewall::tryFrom($firewall)?->loginRoute(),
            'Your session was ended for security reasons. Please sign in again.',
        );
    }
}
