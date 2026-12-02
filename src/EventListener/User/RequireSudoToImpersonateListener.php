<?php

declare(strict_types=1);

namespace App\EventListener\User;

use App\Entity\User\User;
use App\Security\User\SudoVoter;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Security\Core\Authentication\Token\SwitchUserToken;
use Symfony\Component\Security\Core\Authorization\AccessDecision;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Http\Event\SwitchUserEvent;
use Symfony\Component\Security\Http\SecurityEvents;

/**
 * Puts starting an impersonation behind sudo, so that the grant an administrator has can be used in place of the one
 * the account being impersonated would otherwise have to give. An administrator does not know the password of the
 * member they are impersonating, so without this the administration is unreachable from inside an impersonation.
 *
 * `SwitchUserListener` has already decided the administrator may switch by the time this runs, and has not yet put
 * the new token in storage, so the grant is still read for the administrator here. Refusing with the `SUDO` attribute
 * sends them through Symfony's re-authentication flow to the confirmation form, which returns them to the address
 * they requested.
 *
 * The event that ends an impersonation has the original token rather than a `SwitchUserToken`, and is never refused:
 * an administrator whose grant expired while impersonating has to be able to get back to their own account.
 *
 * A deleted account is refused whatever the grant: its member has left the association, and there is no site state
 * left to inspect as them.
 */
#[AsEventListener(event: SecurityEvents::SWITCH_USER)]
final class RequireSudoToImpersonateListener
{
    public function __construct(private readonly AuthorizationCheckerInterface $authorizationChecker)
    {
    }

    public function __invoke(SwitchUserEvent $event): void
    {
        if (!$event->getToken() instanceof SwitchUserToken) {
            return;
        }

        $target = $event->getTargetUser();
        if (
            $target instanceof User
            && $target->member->deleted
        ) {
            throw new AccessDeniedException('A deleted account cannot be impersonated.');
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

        $exception = new AccessDeniedException('Impersonating somebody is behind sudo.');
        $exception->setAttributes(SudoVoter::ATTRIBUTE);
        $exception->setAccessDecision($accessDecision);

        throw $exception;
    }
}
