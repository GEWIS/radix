<?php

declare(strict_types=1);

namespace App\Tests\Security\User;

use App\Security\User\TokenRoleRefresher;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authentication\Token\AbstractToken;
use Symfony\Component\Security\Core\Authentication\Token\RememberMeToken;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\SwitchUserToken;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken;

final class TokenRoleRefresherTest extends TestCase
{
    public function testRebuildingAUsernamePasswordTokenKeepsItsAttributes(): void
    {
        $storage = new TokenStorage();
        $old = $this->user(['ROLE_MEMBER']);
        $token = new UsernamePasswordToken(
            $old,
            'main',
            $old->getRoles(),
        );
        $token->setAttribute(
            'proof',
            'password',
        );
        $storage->setToken($token);

        $new = $this->user(['ROLE_MEMBER', 'ROLE_ADMIN']);
        $this->refresher($storage)->refreshFor($new);

        $refreshed = $storage->getToken();
        self::assertInstanceOf(
            UsernamePasswordToken::class,
            $refreshed,
        );
        self::assertSame(
            $new,
            $refreshed->getUser(),
        );
        self::assertSame(
            [
                'ROLE_MEMBER',
                'ROLE_ADMIN',
            ],
            $refreshed->getRoleNames(),
        );
        self::assertSame(
            'password',
            $refreshed->getAttribute('proof'),
        );
    }

    public function testRebuildingARememberMeTokenDoesNotPromoteItToFullAuthentication(): void
    {
        $storage = new TokenStorage();
        $old = $this->user(['ROLE_MEMBER']);
        $storage->setToken(new RememberMeToken($old, 'main'));

        $new = $this->user(['ROLE_MEMBER', 'ROLE_ADMIN']);
        $this->refresher($storage)->refreshFor($new);

        $refreshed = $storage->getToken();
        self::assertInstanceOf(
            RememberMeToken::class,
            $refreshed,
        );
        self::assertSame(
            $new,
            $refreshed->getUser(),
        );
        self::assertSame(
            [
                'ROLE_MEMBER',
                'ROLE_ADMIN',
            ],
            $refreshed->getRoleNames(),
        );
    }

    public function testRebuildingAnImpersonationKeepsTheOriginalToken(): void
    {
        $storage = new TokenStorage();
        $administrator = $this->user(['ROLE_ADMIN']);
        $original = new UsernamePasswordToken(
            $administrator,
            'main',
            $administrator->getRoles(),
        );
        $old = $this->user(['ROLE_MEMBER']);
        $storage->setToken(new SwitchUserToken($old, 'main', $old->getRoles(), $original, '/en/admin/users'));

        $new = $this->user(['ROLE_MEMBER', 'ROLE_ADMIN']);
        $this->refresher($storage)->refreshFor($new);

        $refreshed = $storage->getToken();
        self::assertInstanceOf(
            SwitchUserToken::class,
            $refreshed,
        );
        self::assertSame(
            $new,
            $refreshed->getUser(),
        );
        self::assertSame(
            [
                'ROLE_MEMBER',
                'ROLE_ADMIN',
            ],
            $refreshed->getRoleNames(),
        );
        self::assertSame(
            $original,
            $refreshed->getOriginalToken(),
        );
        self::assertSame(
            '/en/admin/users',
            $refreshed->getOriginatedFromUri(),
        );
    }

    public function testRebuildingAPostAuthenticationTokenKeepsItsKind(): void
    {
        $storage = new TokenStorage();
        $old = $this->user(['ROLE_MEMBER']);
        $storage->setToken(new PostAuthenticationToken($old, 'main', $old->getRoles()));

        $new = $this->user(['ROLE_MEMBER', 'ROLE_ADMIN']);
        $this->refresher($storage)->refreshFor($new);

        $refreshed = $storage->getToken();
        self::assertInstanceOf(
            PostAuthenticationToken::class,
            $refreshed,
        );
        self::assertSame(
            $new,
            $refreshed->getUser(),
        );
        self::assertSame(
            [
                'ROLE_MEMBER',
                'ROLE_ADMIN',
            ],
            $refreshed->getRoleNames(),
        );
    }

    public function testAnUnchangedAccountLeavesTheTokenAlone(): void
    {
        $storage = new TokenStorage();
        $old = $this->user(['ROLE_MEMBER']);
        $token = new UsernamePasswordToken(
            $old,
            'main',
            $old->getRoles(),
        );
        $storage->setToken($token);

        $this->refresher($storage)->refreshFor($old);

        self::assertSame(
            $token,
            $storage->getToken(),
        );
    }

    public function testATokenForAnotherAccountIsLeftAlone(): void
    {
        $storage = new TokenStorage();
        $old = $this->user(['ROLE_MEMBER']);
        $token = new UsernamePasswordToken(
            $old,
            'main',
            $old->getRoles(),
        );
        $storage->setToken($token);

        $other = $this->user(
            [
                'ROLE_MEMBER',
                'ROLE_ADMIN',
            ],
            '8002',
        );
        $this->refresher($storage)->refreshFor($other);

        self::assertSame(
            $token,
            $storage->getToken(),
        );
    }

    public function testAnUnknownTokenKindIsLeftAlone(): void
    {
        $storage = new TokenStorage();
        $old = $this->user(['ROLE_MEMBER']);
        $token = new class ($old->getRoles()) extends AbstractToken {
        };
        $token->setUser($old);
        $storage->setToken($token);

        $this->refresher($storage)->refreshFor($this->user(['ROLE_MEMBER', 'ROLE_ADMIN']));

        self::assertSame(
            $token,
            $storage->getToken(),
        );
    }

    private function refresher(TokenStorage $storage): TokenRoleRefresher
    {
        return new TokenRoleRefresher($storage);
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
}
