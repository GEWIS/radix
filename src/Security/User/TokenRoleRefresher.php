<?php

declare(strict_types=1);

namespace App\Security\User;

use Symfony\Component\Security\Core\Authentication\Token\AbstractToken;
use Symfony\Component\Security\Core\Authentication\Token\RememberMeToken;
use Symfony\Component\Security\Core\Authentication\Token\SwitchUserToken;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken;

/**
 * Rebuilds a token so its stored role names match the account's current roles.
 *
 * A token keeps its own role names, separate from the user's roles. Replacing the token with the same kind and
 * attributes lets a session take up changed roles without being deauthenticated by Symfony's user refresh.
 */
final readonly class TokenRoleRefresher
{
    public function refresh(
        TokenInterface $token,
        UserInterface $user,
    ): ?AbstractToken {
        if (
            !$token instanceof AbstractToken
            || $token->getUser()?->getUserIdentifier() !== $user->getUserIdentifier()
        ) {
            return null;
        }

        $roles = $user->getRoles();
        if ($token->getRoleNames() === $roles) {
            return null;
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
            return null;
        }

        $replacement->setAttributes($token->getAttributes());

        return $replacement;
    }
}
