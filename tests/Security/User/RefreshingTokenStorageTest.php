<?php

declare(strict_types=1);

namespace App\Tests\Security\User;

use App\Security\User\RefreshingTokenStorage;
use App\Security\User\TokenRoleRefresher;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\User\UserInterface;

final class RefreshingTokenStorageTest extends TestCase
{
    public function testAnUnmarkedTokenIsStoredUnchanged(): void
    {
        $inner = new TokenStorage();
        $storage = new RefreshingTokenStorage(
            $inner,
            new TokenRoleRefresher(),
        );
        $user = $this->user(['ROLE_MEMBER']);
        $token = new UsernamePasswordToken(
            $user,
            'main',
            ['ROLE_ADMIN'],
        );

        $storage->setToken($token);

        self::assertSame(
            $token,
            $storage->getToken(),
        );
        self::assertSame(
            ['ROLE_ADMIN'],
            $token->getRoleNames(),
        );
    }

    public function testAMarkedTokenIsRebuiltWithItsUsersCurrentRoles(): void
    {
        $inner = new TokenStorage();
        $storage = new RefreshingTokenStorage(
            $inner,
            new TokenRoleRefresher(),
        );
        $old = $this->user(['ROLE_MEMBER']);
        $new = $this->user(['ROLE_MEMBER', 'ROLE_ACTIVE_MEMBER']);
        $token = new UsernamePasswordToken(
            $old,
            'main',
            $old->getRoles(),
        );

        $storage->markForRoleRefresh($token);
        $token->setUser($new);
        $storage->setToken($token);

        $refreshed = $storage->getToken();
        self::assertInstanceOf(
            UsernamePasswordToken::class,
            $refreshed,
        );
        self::assertNotSame(
            $token,
            $refreshed,
        );
        self::assertSame(
            $new,
            $refreshed->getUser(),
        );
        self::assertSame(
            [
                'ROLE_MEMBER',
                'ROLE_ACTIVE_MEMBER',
            ],
            $refreshed->getRoleNames(),
        );
    }

    public function testClearingTheTokenDropsPendingRefreshes(): void
    {
        $inner = new TokenStorage();
        $storage = new RefreshingTokenStorage(
            $inner,
            new TokenRoleRefresher(),
        );
        $old = $this->user(['ROLE_MEMBER']);
        $new = $this->user(['ROLE_MEMBER', 'ROLE_ACTIVE_MEMBER']);
        $token = new UsernamePasswordToken(
            $old,
            'main',
            $old->getRoles(),
        );

        $storage->markForRoleRefresh($token);
        $storage->setToken(null);
        $token->setUser($new);
        $storage->setToken($token);

        self::assertSame(
            $token,
            $storage->getToken(),
        );
        self::assertSame(
            ['ROLE_MEMBER'],
            $token->getRoleNames(),
        );
    }

    public function testResettingTheStorageClearsInnerStorageInitializerAndPendingRefreshes(): void
    {
        $inner = new TokenStorage();
        $storage = new RefreshingTokenStorage(
            $inner,
            new TokenRoleRefresher(),
        );
        $initialized = false;
        $storage->setInitializer(
            static function () use (&$initialized): void {
                $initialized = true;
            },
        );
        $old = $this->user(['ROLE_MEMBER']);
        $new = $this->user(['ROLE_MEMBER', 'ROLE_ACTIVE_MEMBER']);
        $token = new UsernamePasswordToken(
            $old,
            'main',
            $old->getRoles(),
        );

        $storage->markForRoleRefresh($token);
        $storage->reset();

        self::assertNull($storage->getToken());
        self::assertNull($inner->getToken());
        self::assertFalse($initialized);

        $token->setUser($new);
        $storage->setToken($token);
        self::assertSame(
            $token,
            $storage->getToken(),
        );
        self::assertSame(
            ['ROLE_MEMBER'],
            $token->getRoleNames(),
        );
    }

    /**
     * @param string[] $roles
     */
    private function user(array $roles): UserInterface
    {
        return new class ($roles) implements UserInterface {
            /**
             * @param string[] $roles
             */
            public function __construct(
                private readonly array $roles,
            ) {
            }

            /**
             * @return string[]
             */
            public function getRoles(): array
            {
                return $this->roles;
            }

            public function getUserIdentifier(): string
            {
                return '8001';
            }
        };
    }
}
