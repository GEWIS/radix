<?php

declare(strict_types=1);

namespace App\EventListener\User;

use App\Security\User\RefreshingTokenStorage;
use App\Security\User\TokenRoleRefresher;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Security\Core\Authentication\Token\AbstractToken;
use Symfony\Component\Security\Core\Role\RoleHierarchyInterface;
use Symfony\Component\Security\Core\User\EquatableInterface;
use Symfony\Component\Security\Core\User\LegacyPasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Event\CheckRefreshedUserEvent;

use function array_diff;
use function array_map;
use function hash;
use function strlen;

/**
 * Keeps a session alive when the only change on its account is one or more roles it gained.
 *
 * Symfony deauthenticates when a refresh finds the token's stored role names differ from the reloaded account's roles.
 * A body installation only adds roles, so the session can carry the new roles instead of signing the member out.
 * Credential changes, failed user checks, role removals and role replacements still deauthenticate. The listener
 * clears the verdict only for additions that the token can carry and marks the token for replacement by
 * RefreshingTokenStorage.
 */
#[AsEventListener(
    event: CheckRefreshedUserEvent::class,
    dispatcher: 'security.event_dispatcher.main',
)]
final readonly class RoleAdditionTokenRefreshListener
{
    public function __construct(
        private RefreshingTokenStorage $tokenStorage,
        private RoleHierarchyInterface $roleHierarchy,
        private TokenRoleRefresher $tokenRoleRefresher,
    ) {
    }

    public function __invoke(CheckRefreshedUserEvent $event): void
    {
        if (
            !$event->isUserChanged()
            || null !== $event->getException()
        ) {
            return;
        }

        $token = $event->getToken();
        $originalUser = $event->getOriginalUser();
        $refreshedUser = $event->getRefreshedUser();

        if (
            !$token instanceof AbstractToken
            || $this->hasChangedOutsideRoles(
                $originalUser,
                $refreshedUser,
            )
        ) {
            return;
        }

        $oldRoles = $this->roleHierarchy->getReachableRoleNames($token->getRoleNames());
        $newRoles = $this->roleHierarchy->getReachableRoleNames(array_map('strval', $refreshedUser->getRoles()));

        if (
            [] !== array_diff(
                $oldRoles,
                $newRoles,
            )
            || [] === array_diff(
                $newRoles,
                $oldRoles,
            )
        ) {
            return;
        }

        // Tokens the refresher cannot rebuild would keep their old roles even though the session stays signed in.
        if (
            null === $this->tokenRoleRefresher->refresh(
                $token,
                $refreshedUser,
            )
        ) {
            return;
        }

        $event->setUserChanged(false);
        $this->tokenStorage->markForRoleRefresh($token);
    }

    /**
     * Mirrors ContextListener::hasUserChanged() without roles, so the verdict is only cleared when roles are the
     * sole difference between the stored and the reloaded account.
     */
    private function hasChangedOutsideRoles(
        UserInterface $original,
        UserInterface $refreshed,
    ): bool {
        if ($original instanceof EquatableInterface) {
            return !$original->isEqualTo($refreshed);
        }

        if (
            $original instanceof PasswordAuthenticatedUserInterface
            || $refreshed instanceof PasswordAuthenticatedUserInterface
        ) {
            if (
                !$original instanceof PasswordAuthenticatedUserInterface
                || !$refreshed instanceof PasswordAuthenticatedUserInterface
            ) {
                return true;
            }

            $originalPassword = $original->getPassword();
            $refreshedPassword = $refreshed->getPassword();

            if (
                null !== $originalPassword
                && $refreshedPassword !== $originalPassword
                && (
                    8 !== strlen($originalPassword)
                    || hash(
                        'crc32c',
                        $refreshedPassword ?? '',
                    ) !== $originalPassword
                )
            ) {
                return true;
            }

            if (
                ($original instanceof LegacyPasswordAuthenticatedUserInterface)
                !== ($refreshed instanceof LegacyPasswordAuthenticatedUserInterface)
            ) {
                return true;
            }

            if (
                $original instanceof LegacyPasswordAuthenticatedUserInterface
                && $refreshed instanceof LegacyPasswordAuthenticatedUserInterface
                && $original->getSalt() !== $refreshed->getSalt()
            ) {
                return true;
            }
        }

        return $original->getUserIdentifier() !== $refreshed->getUserIdentifier();
    }
}
