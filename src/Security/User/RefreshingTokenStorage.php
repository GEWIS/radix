<?php

declare(strict_types=1);

namespace App\Security\User;

use IgorPhp\IgorBundle\Attribute\WorkerSafe;
use Override;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\DependencyInjection\Attribute\AutowireDecorated;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use WeakMap;

/**
 * Replaces a refreshed token with one carrying the account's newly added roles.
 *
 * ContextListener decides whether a refreshed user still matches the token and then writes the token back through
 * TokenStorage. The refresh event cannot replace the token itself, so the listener marks the token and this storage
 * rebuilds it as it is written. Other writes pass through unchanged, so callers that set the token's roles directly
 * keep them. It extends the concrete TokenStorage because LazyFirewallContext requires that type.
 */
#[AsDecorator(decorates: 'security.untracked_token_storage')]
final class RefreshingTokenStorage extends TokenStorage
{
    /** @var WeakMap<TokenInterface, true> */
    private WeakMap $markedForRefresh;

    public function __construct(
        #[AutowireDecorated]
        #[WorkerSafe(
            reason: 'The decorator forwards token writes to the decorated storage and resets it in reset().',
        )]
        private readonly TokenStorage $decorated,
        private readonly TokenRoleRefresher $tokenRoleRefresher,
    ) {
        $this->markedForRefresh = new WeakMap();
    }

    public function markForRoleRefresh(TokenInterface $token): void
    {
        $this->markedForRefresh[$token] = true;
    }

    #[Override]
    public function getToken(): ?TokenInterface
    {
        return $this->decorated->getToken();
    }

    #[Override]
    public function setToken(?TokenInterface $token): void
    {
        if (null === $token) {
            $this->markedForRefresh = new WeakMap();
            $this->decorated->setToken(null);

            return;
        }

        if (isset($this->markedForRefresh[$token])) {
            unset($this->markedForRefresh[$token]);

            $user = $token->getUser();
            if (null !== $user) {
                $token = $this->tokenRoleRefresher->refresh(
                    $token,
                    $user,
                ) ?? $token;
            }
        }

        $this->decorated->setToken($token);
    }

    /**
     * @param (callable(): mixed)|null $initializer
     */
    #[Override]
    public function setInitializer(?callable $initializer): void
    {
        $this->decorated->setInitializer($initializer);
    }

    #[Override]
    public function reset(): void
    {
        $this->markedForRefresh = new WeakMap();
        $this->decorated->reset();
    }
}
