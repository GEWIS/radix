<?php

declare(strict_types=1);

namespace App\Tests\Security\User;

use App\Security\User\TokenRoleRefresher;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authentication\Token\AbstractToken;
use Symfony\Component\Security\Core\Authentication\Token\RememberMeToken;
use Symfony\Component\Security\Core\Authentication\Token\SwitchUserToken;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken;

final class TokenRoleRefresherTest extends TestCase
{
    public function testRebuildingAUsernamePasswordTokenKeepsItsAttributes(): void
    {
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

        $new = $this->user(['ROLE_MEMBER', 'ROLE_ADMIN']);
        $refreshed = $this->refresher()->refresh(
            $token,
            $new,
        );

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
        $old = $this->user(['ROLE_MEMBER']);
        $token = new RememberMeToken(
            $old,
            'main',
        );

        $new = $this->user(['ROLE_MEMBER', 'ROLE_ADMIN']);
        $refreshed = $this->refresher()->refresh(
            $token,
            $new,
        );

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
        $administrator = $this->user(['ROLE_ADMIN']);
        $original = new UsernamePasswordToken(
            $administrator,
            'main',
            $administrator->getRoles(),
        );
        $old = $this->user(['ROLE_MEMBER']);
        $token = new SwitchUserToken(
            $old,
            'main',
            $old->getRoles(),
            $original,
            '/en/admin/users',
        );

        $new = $this->user(['ROLE_MEMBER', 'ROLE_ADMIN']);
        $refreshed = $this->refresher()->refresh(
            $token,
            $new,
        );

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
        $old = $this->user(['ROLE_MEMBER']);
        $token = new PostAuthenticationToken(
            $old,
            'main',
            $old->getRoles(),
        );

        $new = $this->user(['ROLE_MEMBER', 'ROLE_ADMIN']);
        $refreshed = $this->refresher()->refresh(
            $token,
            $new,
        );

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
        $old = $this->user(['ROLE_MEMBER']);
        $token = new UsernamePasswordToken(
            $old,
            'main',
            $old->getRoles(),
        );

        self::assertNull(
            $this->refresher()->refresh(
                $token,
                $old,
            ),
        );
    }

    public function testATokenForAnotherAccountIsLeftAlone(): void
    {
        $old = $this->user(['ROLE_MEMBER']);
        $token = new UsernamePasswordToken(
            $old,
            'main',
            $old->getRoles(),
        );

        $other = $this->user(
            [
                'ROLE_MEMBER',
                'ROLE_ADMIN',
            ],
            '8002',
        );

        self::assertNull(
            $this->refresher()->refresh(
                $token,
                $other,
            ),
        );
    }

    public function testAnUnknownTokenKindIsLeftAlone(): void
    {
        $old = $this->user(['ROLE_MEMBER']);
        $token = new class ($old->getRoles()) extends AbstractToken {
        };
        $token->setUser($old);

        self::assertNull(
            $this->refresher()->refresh(
                $token,
                $this->user(['ROLE_MEMBER', 'ROLE_ADMIN']),
            ),
        );
    }

    private function refresher(): TokenRoleRefresher
    {
        return new TokenRoleRefresher();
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
