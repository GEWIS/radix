<?php

declare(strict_types=1);

namespace App\EventListener\User;

use App\Security\User\SudoArea;
use App\Security\User\SudoVoter;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\Security\Core\Authorization\AccessDecision;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Http\Firewall;

/**
 * Requires a live sudo grant on every address {@see SudoArea} names, rather than on the actions a developer
 * remembered to mark.
 *
 * It runs after the firewall, so `access_control` decides the roles first and a user who may not have access at all is
 * sent to the login page instead of a password prompt. The `SUDO` attribute on the exception lets Symfony's
 * `ExceptionListener` start the re-authentication through {@see \App\Security\User\SudoReAuthenticationEntryPoint}.
 *
 * Live components are served under `/_components` and declare `#[IsGranted(SudoVoter::ATTRIBUTE)]` themselves.
 */
#[AsEventListener(
    event: RequestEvent::class,
    after: Firewall::class . '::onKernelRequest',
)]
final class SudoEnforcementListener
{
    public function __construct(
        private readonly AuthorizationCheckerInterface $authorizationChecker,
        private readonly SudoArea $area,
    ) {
    }

    public function __invoke(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        // Starting an impersonation is guarded by RequireSudoToImpersonateListener, on the switch-user event, which
        // runs before the token is replaced. This listener runs after the firewall, so it would otherwise refuse an
        // `_exit` once the administrator's grant has expired; exiting must never need a grant.
        if ('admin_impersonate' === $event->getRequest()->attributes->get('_route')) {
            return;
        }

        if (!$this->area->covers($event->getRequest())) {
            return;
        }

        $accessDecision = new AccessDecision();
        if (
            $this->authorizationChecker->isGranted(
                SudoVoter::ATTRIBUTE,
                null,
                $accessDecision,
            )
        ) {
            return;
        }

        $exception = new AccessDeniedException('This part of the site is behind sudo.');
        $exception->setAttributes(SudoVoter::ATTRIBUTE);
        $exception->setAccessDecision($accessDecision);

        throw $exception;
    }
}
