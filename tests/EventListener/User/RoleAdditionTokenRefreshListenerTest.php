<?php

declare(strict_types=1);

namespace App\Tests\EventListener\User;

use App\EventListener\User\RoleAdditionTokenRefreshListener;
use App\Security\User\RefreshingTokenStorage;
use App\Security\User\TokenRoleRefresher;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authentication\Token\AbstractToken;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Role\RoleHierarchy;
use Symfony\Component\Security\Core\User\EquatableInterface;
use Symfony\Component\Security\Core\User\LegacyPasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Event\CheckRefreshedUserEvent;

final class RoleAdditionTokenRefreshListenerTest extends TestCase
{
    public function testAddedRolesClearTheChangedFlagAndRebuildTheToken(): void
    {
        $storage = $this->storage();
        $old = $this->user(['ROLE_MEMBER']);
        $new = $this->user(['ROLE_MEMBER', 'ROLE_ACTIVE_MEMBER']);
        $token = new UsernamePasswordToken(
            $old,
            'main',
            $old->getRoles(),
        );
        $event = new CheckRefreshedUserEvent(
            $token,
            $old,
            $new,
            true,
        );

        $this->listener($storage)->__invoke($event);

        self::assertFalse($event->isUserChanged());

        $token->setUser($new);
        $storage->setToken($token);
        $refreshed = $storage->getToken();
        self::assertInstanceOf(
            UsernamePasswordToken::class,
            $refreshed,
        );
        self::assertSame(
            [
                'ROLE_MEMBER',
                'ROLE_ACTIVE_MEMBER',
            ],
            $refreshed->getRoleNames(),
        );
    }

    public function testAnActiveMemberUpgradeCountsAsAnAddedRole(): void
    {
        $storage = $this->storage();
        $old = $this->user(['ROLE_MEMBER']);
        $new = $this->user(['ROLE_ACTIVE_MEMBER']);
        $token = new UsernamePasswordToken(
            $old,
            'main',
            $old->getRoles(),
        );
        $event = new CheckRefreshedUserEvent(
            $token,
            $old,
            $new,
            true,
        );
        $listener = new RoleAdditionTokenRefreshListener(
            $storage,
            new RoleHierarchy([
                'ROLE_ACTIVE_MEMBER' => [
                    'ROLE_MEMBER',
                    'ROLE_USER',
                ],
                'ROLE_MEMBER' => ['ROLE_USER'],
            ]),
            new TokenRoleRefresher(),
        );

        $listener->__invoke($event);

        self::assertFalse($event->isUserChanged());
    }

    public function testRemovedRolesStillRequireSigningInAgain(): void
    {
        $storage = $this->storage();
        $old = $this->user(['ROLE_MEMBER', 'ROLE_ACTIVE_MEMBER']);
        $new = $this->user(['ROLE_MEMBER']);
        $token = new UsernamePasswordToken(
            $old,
            'main',
            $old->getRoles(),
        );
        $event = new CheckRefreshedUserEvent(
            $token,
            $old,
            $new,
            true,
        );

        $this->listener($storage)->__invoke($event);

        self::assertTrue($event->isUserChanged());
    }

    public function testReplacingARoleStillRequiresSigningInAgain(): void
    {
        $storage = $this->storage();
        $old = $this->user(['ROLE_MEMBER', 'ROLE_ACTIVE_MEMBER']);
        $new = $this->user(['ROLE_MEMBER', 'ROLE_COMPANY_ADMIN']);
        $token = new UsernamePasswordToken(
            $old,
            'main',
            $old->getRoles(),
        );
        $event = new CheckRefreshedUserEvent(
            $token,
            $old,
            $new,
            true,
        );

        $this->listener($storage)->__invoke($event);

        self::assertTrue($event->isUserChanged());
    }

    public function testUnchangedRolesStillRequireSigningInAgainForOtherChanges(): void
    {
        $storage = $this->storage();
        $old = $this->user(['ROLE_MEMBER']);
        $token = new UsernamePasswordToken(
            $old,
            'main',
            $old->getRoles(),
        );
        $event = new CheckRefreshedUserEvent(
            $token,
            $old,
            $old,
            true,
        );

        $this->listener($storage)->__invoke($event);

        self::assertTrue($event->isUserChanged());
    }

    public function testAPasswordChangeIsNotAcceptedEvenWhenRolesWereAdded(): void
    {
        $storage = $this->storage();
        $old = $this->userWithPassword(
            ['ROLE_MEMBER'],
            'old-hash',
        );
        $new = $this->userWithPassword(
            [
                'ROLE_MEMBER',
                'ROLE_ACTIVE_MEMBER',
            ],
            'new-hash',
        );
        $token = new UsernamePasswordToken(
            $old,
            'main',
            $old->getRoles(),
        );
        $event = new CheckRefreshedUserEvent(
            $token,
            $old,
            $new,
            true,
        );

        $this->listener($storage)->__invoke($event);

        self::assertTrue($event->isUserChanged());
    }

    public function testAnIdentifierChangeIsNotAcceptedEvenWhenRolesWereAdded(): void
    {
        $storage = $this->storage();
        $old = $this->user(
            ['ROLE_MEMBER'],
            '8001',
        );
        $new = $this->user(
            [
                'ROLE_MEMBER',
                'ROLE_ACTIVE_MEMBER',
            ],
            '8002',
        );
        $token = new UsernamePasswordToken(
            $old,
            'main',
            $old->getRoles(),
        );
        $event = new CheckRefreshedUserEvent(
            $token,
            $old,
            $new,
            true,
        );

        $this->listener($storage)->__invoke($event);

        self::assertTrue($event->isUserChanged());
    }

    public function testAFailedUserCheckIsNotAcceptedEvenWhenRolesWereAdded(): void
    {
        $storage = $this->storage();
        $old = $this->user(['ROLE_MEMBER']);
        $new = $this->user(['ROLE_MEMBER', 'ROLE_ACTIVE_MEMBER']);
        $token = new UsernamePasswordToken(
            $old,
            'main',
            $old->getRoles(),
        );
        $event = new CheckRefreshedUserEvent(
            $token,
            $old,
            $new,
            true,
        );
        $event->setUserChanged(
            true,
            new AuthenticationException('account disabled'),
        );

        $this->listener($storage)->__invoke($event);

        self::assertTrue($event->isUserChanged());
    }

    public function testAnUnsupportedTokenKindIsNotKeptAlive(): void
    {
        $storage = $this->storage();
        $old = $this->user(['ROLE_MEMBER']);
        $new = $this->user(['ROLE_MEMBER', 'ROLE_ACTIVE_MEMBER']);
        $token = new class ($old->getRoles()) extends AbstractToken {
        };
        $token->setUser($old);
        $event = new CheckRefreshedUserEvent(
            $token,
            $old,
            $new,
            true,
        );

        $this->listener($storage)->__invoke($event);

        self::assertTrue($event->isUserChanged());
    }

    public function testAnEquatableUserThatReportsADifferenceIsNotAccepted(): void
    {
        $storage = $this->storage();
        $old = $this->equatableUser(['ROLE_MEMBER']);
        $new = $this->userWithPassword(
            [
                'ROLE_MEMBER',
                'ROLE_ACTIVE_MEMBER',
            ],
            'same-hash',
        );
        $token = new UsernamePasswordToken(
            $old,
            'main',
            $old->getRoles(),
        );
        $event = new CheckRefreshedUserEvent(
            $token,
            $old,
            $new,
            true,
        );

        $this->listener($storage)->__invoke($event);

        self::assertTrue($event->isUserChanged());
    }

    public function testALegacyPasswordSaltChangeIsNotAccepted(): void
    {
        $storage = $this->storage();
        $old = $this->userWithLegacyPassword(
            ['ROLE_MEMBER'],
            'same-hash',
            'old-salt',
        );
        $new = $this->userWithLegacyPassword(
            [
                'ROLE_MEMBER',
                'ROLE_ACTIVE_MEMBER',
            ],
            'same-hash',
            'new-salt',
        );
        $token = new UsernamePasswordToken(
            $old,
            'main',
            $old->getRoles(),
        );
        $event = new CheckRefreshedUserEvent(
            $token,
            $old,
            $new,
            true,
        );

        $this->listener($storage)->__invoke($event);

        self::assertTrue($event->isUserChanged());
    }

    private function storage(): RefreshingTokenStorage
    {
        return new RefreshingTokenStorage(
            new TokenStorage(),
            new TokenRoleRefresher(),
        );
    }

    private function listener(RefreshingTokenStorage $storage): RoleAdditionTokenRefreshListener
    {
        return new RoleAdditionTokenRefreshListener(
            $storage,
            new RoleHierarchy([]),
            new TokenRoleRefresher(),
        );
    }

    /**
     * @param string[]         $roles
     * @param non-empty-string $identifier
     */
    private function user(
        array $roles,
        string $identifier = '8001',
    ): UserInterface {
        return new class ($roles, $identifier) implements UserInterface {
            /**
             * @param string[] $roles
             */
            public function __construct(
                private readonly array $roles,
                /** @var non-empty-string */
                private readonly string $identifier,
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
                return $this->identifier;
            }
        };
    }

    /**
     * @param string[]         $roles
     * @param non-empty-string $identifier
     */
    private function userWithPassword(
        array $roles,
        string $password,
        string $identifier = '8001',
    ): UserInterface {
        return new class ($roles, $password, $identifier) implements UserInterface, PasswordAuthenticatedUserInterface {
            /**
             * @param string[] $roles
             */
            public function __construct(
                private readonly array $roles,
                private readonly string $password,
                /** @var non-empty-string */
                private readonly string $identifier,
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
                return $this->identifier;
            }

            public function getPassword(): string
            {
                return $this->password;
            }
        };
    }

    /**
     * @param string[] $roles
     */
    private function equatableUser(array $roles): UserInterface
    {
        return new class ($roles) implements UserInterface, PasswordAuthenticatedUserInterface, EquatableInterface {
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

            public function getPassword(): string
            {
                return 'same-hash';
            }

            public function isEqualTo(UserInterface $user): bool
            {
                return false;
            }
        };
    }

    /**
     * @param string[] $roles
     */
    private function userWithLegacyPassword(
        array $roles,
        string $password,
        string $salt,
    ): UserInterface {
        return new class ($roles, $password, $salt) implements UserInterface, LegacyPasswordAuthenticatedUserInterface {
            /**
             * @param string[] $roles
             */
            public function __construct(
                private readonly array $roles,
                private readonly string $password,
                private readonly string $salt,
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

            public function getPassword(): string
            {
                return $this->password;
            }

            public function getSalt(): string
            {
                return $this->salt;
            }
        };
    }
}
