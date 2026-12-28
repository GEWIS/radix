<?php

declare(strict_types=1);

namespace App\Security\User;

use Symfony\Component\Security\Core\Authentication\Token\AbstractToken;
use Symfony\Component\Security\Core\Authentication\Token\RememberMeToken;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\SwitchUserToken;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken;

/**
 * Rebuilds the current session's token after the account's roles have changed.
 *
 * A token keeps its own role names, separate from the user's roles, and Symfony deauthenticates the session when a
 * refresh finds them different. Enrolling MFA under enforcement is such a change: the protected roles withheld at
 * sign-in are restored once the second factor exists. Replacing the token with the same kind and attributes keeps the
 * session signed in with the new roles.
 */
final readonly class TokenRoleRefresher
{
    public function __construct(
        private TokenStorageInterface $tokenStorage,
    ) {
    }

    public function refreshFor(UserInterface $user): void
    {
        $token = $this->tokenStorage->getToken();

        if (
            !$token instanceof AbstractToken
            || $token->getUser()?->getUserIdentifier() !== $user->getUserIdentifier()
        ) {
            return;
        }

        $roles = $user->getRoles();
        if ($token->getRoleNames() === $roles) {
            return;
        }

        $replacement = match (true) {
            $token instanceof SwitchUserToken => new SwitchUserToken(
                $user,
                $token->getFirewallName(),
                $roles,
                $token->getOriginalToken(),
                $token->getOriginatedFromUri(),
            ),
            $token instanceof RememberMeToken => new RememberMeToken(
                $user,
                $token->getFirewallName(),
            ),
            $token instanceof PostAuthenticationToken => new PostAuthenticationToken(
                $user,
                $token->getFirewallName(),
                $roles,
            ),
            $token instanceof UsernamePasswordToken => new UsernamePasswordToken(
                $user,
                $token->getFirewallName(),
                $roles,
            ),
            default => null,
        };

        if (null === $replacement) {
            return;
        }

        $replacement->setAttributes($token->getAttributes());
        $this->tokenStorage->setToken($replacement);
    }
}
