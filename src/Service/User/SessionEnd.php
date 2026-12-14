<?php

declare(strict_types=1);

namespace App\Service\User;

use App\Entity\Application\Enums\AlertTypes;
use App\Security\User\SudoMode;
use App\Service\Application\RealtimeRevoker;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Ends the session of the current request, as the security guards do on logout: clears the security token, revokes
 * the sudo grant, invalidates the PHP session, revokes the realtime subscription, and redirects the browser to the
 * firewall's login page with a warning.
 *
 * The order of these steps is contractual. The token is cleared before the session is invalidated, or Symfony's
 * ContextListener writes it back to the new session on kernel.response and the next request is silently
 * re-authenticated. The sudo grant is revoked before the invalidation, which replaces the session ID it is keyed
 * by. The realtime revoke clears the browser's cookie and does not depend on the session.
 */
final readonly class SessionEnd
{
    public function __construct(
        private TokenStorageInterface $tokenStorage,
        private SudoMode $sudoMode,
        private RealtimeRevoker $realtime,
        private UrlGeneratorInterface $urlGenerator,
        private TranslatorInterface $translator,
    ) {
    }

    /**
     * A null $loginRoute means the firewall has no login page to redirect to; the session is still torn down, but
     * no warning is flashed and no response is set.
     */
    public function end(
        RequestEvent $event,
        ?string $loginRoute,
        string $message,
    ): void {
        $this->tokenStorage->setToken(null);

        $this->sudoMode->revoke();

        $session = $event->getRequest()->getSession();
        $session->invalidate();

        $this->realtime->revoke();

        if (null === $loginRoute) {
            return;
        }

        if ($session instanceof Session) {
            $session->getFlashBag()->add(
                AlertTypes::Warning->value,
                $this->translator->trans($message),
            );
        }

        $event->setResponse(new RedirectResponse($this->urlGenerator->generate($loginRoute)));
    }
}
