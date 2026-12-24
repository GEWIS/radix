<?php

declare(strict_types=1);

namespace App\EventListener\User;

use App\Entity\User\User;
use App\Security\User\Firewall;
use App\Service\Scim\UserScimMapper;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Http\Event\OidcAuthorizationRequestEvent;

/**
 * Tells Authentik which identifier belongs to the signed-in member, so re-authentication can skip the
 * identification stage and ask only for the password.
 */
final readonly class OidcLoginHintListener
{
    public function __construct(
        private TokenStorageInterface $tokenStorage,
    ) {
    }

    #[AsEventListener(event: OidcAuthorizationRequestEvent::class)]
    public function __invoke(OidcAuthorizationRequestEvent $event): void
    {
        if (Firewall::Main->value !== $event->getFirewallName()) {
            return;
        }

        $user = $this->tokenStorage->getToken()?->getUser();
        if (!$user instanceof User) {
            return;
        }

        $event->setParam(
            'login_hint',
            UserScimMapper::userNameFor($user->lidnr),
        );
    }
}
