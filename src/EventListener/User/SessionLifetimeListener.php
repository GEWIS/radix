<?php

declare(strict_types=1);

namespace App\EventListener\User;

use App\Entity\Application\Enums\AlertTypes;
use App\Entity\User\Enums\SecurityEventType;
use App\Entity\User\User;
use App\Security\User\Firewall;
use App\Security\User\SudoReAuthenticationEntryPoint;
use App\Service\User\SecurityEventLogger;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;
use Symfony\Contracts\Translation\TranslatorInterface;

use function is_int;

/**
 * Enforces the absolute lifetime of an interactive session.
 *
 * The session cookie and the Valkey expiry both slide while the member is active, but the time recorded at the
 * first sign-in does not: re-authenticating for SUDO must not reset the maximum, or an active member could stay
 * signed in indefinitely by opening the administration once every thirty days.
 */
final readonly class SessionLifetimeListener
{
    public const string SESSION_KEY = '_app_authenticated_at';

    public function __construct(
        private TokenStorageInterface $tokenStorage,
        private SecurityEventLogger $securityEvents,
        private UrlGeneratorInterface $urlGenerator,
        private TranslatorInterface $translator,
        private ClockInterface $clock,
        #[Autowire(param: 'app.session_lifetime')]
        private int $lifetimeSeconds,
    ) {
    }

    #[AsEventListener(
        event: LoginSuccessEvent::class,
        priority: -70,
    )]
    public function onLoginSuccess(LoginSuccessEvent $event): void
    {
        if (Firewall::Main->value !== $event->getFirewallName()) {
            return;
        }

        $request = $event->getRequest();
        if (!$request->hasSession()) {
            return;
        }

        $session = $request->getSession();
        $startedAt = $session->get(self::SESSION_KEY);
        if (!is_int($startedAt)) {
            $startedAt = null;
        }

        $previousToken = $event->getPreviousToken();
        $sameMember = null !== $previousToken
            && null !== $previousToken->getUser()
            && $previousToken->getUserIdentifier() === $event->getUser()->getUserIdentifier();
        $pendingSudo = $session->has(SudoReAuthenticationEntryPoint::SESSION_KEY);

        // SUDO step-up authenticates the same member again; keeping the recorded start time makes the absolute limit
        // independent of how often the member re-proves their identity.
        if (
            (null !== $startedAt)
            && (
                $sameMember
                || $pendingSudo
            )
        ) {
            return;
        }

        $session->set(
            self::SESSION_KEY,
            $this->clock->now()->getTimestamp(),
        );
    }

    #[AsEventListener(
        event: RequestEvent::class,
        priority: 1,
    )]
    public function onRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $token = $this->tokenStorage->getToken();
        if (
            null === $token
            || !$token->getUser() instanceof User
        ) {
            return;
        }

        $request = $event->getRequest();
        if (!$request->hasSession()) {
            return;
        }

        $session = $request->getSession();
        $startedAt = $session->get(self::SESSION_KEY);
        $now = $this->clock->now()->getTimestamp();

        if (!is_int($startedAt)) {
            $session->set(
                self::SESSION_KEY,
                $now,
            );

            return;
        }

        if ($now - $startedAt < $this->lifetimeSeconds) {
            return;
        }

        $user = $token->getUser();
        $this->securityEvents->record(
            SecurityEventType::ReloginForced,
            $user->getUserIdentifier(),
            Firewall::Main->value,
            ['reason' => 'session_lifetime'],
            $request,
        );
        $this->tokenStorage->setToken(null);
        $session->invalidate();

        if ($session instanceof FlashBagAwareSessionInterface) {
            $session->getFlashBag()->add(
                AlertTypes::Warning->value,
                $this->translator->trans('Your session has expired. Please sign in again.'),
            );
        }

        $event->setResponse(new RedirectResponse(
            $this->urlGenerator->generate('user_login'),
        ));
        $event->stopPropagation();
    }
}
