<?php

declare(strict_types=1);

namespace App\Tests\EventListener\User;

use App\Entity\Association\BoardMember;
use App\Entity\Association\Member;
use App\Entity\Register\Enums\BoardFunctions;
use App\Entity\Register\Enums\MembershipTypes;
use App\Entity\User\Enums\UserRoles;
use App\Entity\User\User;
use App\Entity\User\UserRole;
use App\EventListener\User\MfaRoleFilterListener;
use App\Security\User\MfaRequirement;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Security\Core\Authentication\AuthenticationMethod;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Http\Authenticator\AuthenticatorInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;
use Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;
use Symfony\Contracts\Translation\TranslatorInterface;

use function time;

final class MfaRoleFilterListenerTest extends TestCase
{
    public function testProtectedRolesAreWithheldWithoutAnMfaProof(): void
    {
        $user = $this->boardMember();
        $storage = new TokenStorage();
        $storage->setToken(new PostAuthenticationToken(
            $user,
            'main',
            $user->getRoles(),
        ));

        $this->listener($storage)($this->event(
            $user,
            ['pwd'],
        ));

        $token = $storage->getToken();
        self::assertNotNull($token);
        self::assertNotContains(
            UserRoles::Board->value,
            $token->getRoleNames(),
        );
        self::assertNotContains(
            UserRoles::RegisterMemberReadOnly->value,
            $token->getRoleNames(),
        );
        self::assertContains(
            UserRoles::Member->value,
            $token->getRoleNames(),
        );
    }

    public function testProtectedRolesSurviveAnMfaProof(): void
    {
        $user = $this->boardMember();
        $storage = new TokenStorage();
        $storage->setToken(new PostAuthenticationToken(
            $user,
            'main',
            $user->getRoles(),
        ));

        $this->listener($storage)($this->event(
            $user,
            [
                'pwd',
                'mfa',
            ],
        ));

        $token = $storage->getToken();
        self::assertNotNull($token);
        self::assertContains(
            UserRoles::Board->value,
            $token->getRoleNames(),
        );
    }

    public function testProtectedRolesSurviveACarriedMfaProofFromTheSession(): void
    {
        $user = $this->boardMember();
        $storage = new TokenStorage();
        $storage->setToken(new PostAuthenticationToken(
            $user,
            'main',
            $user->getRoles(),
        ));
        $authenticatedToken = new PostAuthenticationToken(
            $user,
            'main',
            $user->getRoles(),
        );
        $authenticatedToken->setAuthenticationProofs([
            AuthenticationMethod::MULTIPLE_FACTORS => time(),
        ]);

        $this->listener($storage)($this->event(
            $user,
            ['pwd'],
            $authenticatedToken,
        ));

        $token = $storage->getToken();
        self::assertNotNull($token);
        self::assertContains(
            UserRoles::Board->value,
            $token->getRoleNames(),
        );
    }

    public function testAnExplicitAdminRoleIsWithheldWithoutAnMfaProof(): void
    {
        $user = $this->ordinaryMember();
        $role = new UserRole();
        $role->role = UserRoles::Admin;
        $role->setExpiration(new DateTimeImmutable('+1 month'));
        $user->getRoleEntities()->add($role);
        self::assertContains(
            UserRoles::Admin->value,
            $user->getRoles(),
        );

        $storage = new TokenStorage();
        $storage->setToken(new PostAuthenticationToken(
            $user,
            'main',
            $user->getRoles(),
        ));

        $this->listener($storage)($this->event(
            $user,
            ['pwd'],
        ));

        $token = $storage->getToken();
        self::assertNotNull($token);
        self::assertNotContains(
            UserRoles::Admin->value,
            $token->getRoleNames(),
        );
    }

    public function testAnOidcSessionLosesProtectedRolesWhenItsProofLacksMfa(): void
    {
        $user = $this->boardMember();
        $storage = new TokenStorage();
        $token = new PostAuthenticationToken(
            $user,
            'main',
            $user->getRoles(),
        );
        $token->setAttribute(
            'oidc_id_token',
            'token',
        );
        $token->setAuthenticationProofs([
            AuthenticationMethod::PASSWORD => time(),
        ]);
        $storage->setToken($token);

        $this->listener($storage)->onRequest(new RequestEvent(
            self::createStub(HttpKernelInterface::class),
            new Request(),
            HttpKernelInterface::MAIN_REQUEST,
        ));

        $filtered = $storage->getToken();
        self::assertNotNull($filtered);
        self::assertNotContains(
            UserRoles::Board->value,
            $filtered->getRoleNames(),
        );
    }

    public function testAnOidcSessionKeepsProtectedRolesWithAnMfaProof(): void
    {
        $user = $this->boardMember();
        $storage = new TokenStorage();
        $token = new PostAuthenticationToken(
            $user,
            'main',
            $user->getRoles(),
        );
        $token->setAttribute(
            'oidc_id_token',
            'token',
        );
        $token->setAuthenticationProofs([
            AuthenticationMethod::MULTIPLE_FACTORS => time(),
        ]);
        $storage->setToken($token);

        $this->listener($storage)->onRequest(new RequestEvent(
            self::createStub(HttpKernelInterface::class),
            new Request(),
            HttpKernelInterface::MAIN_REQUEST,
        ));

        self::assertSame(
            $token,
            $storage->getToken(),
        );
    }

    public function testDisabledEnforcementKeepsProtectedRoles(): void
    {
        $user = $this->boardMember();
        $storage = new TokenStorage();
        $storage->setToken(new PostAuthenticationToken(
            $user,
            'main',
            $user->getRoles(),
        ));

        $listener = new MfaRoleFilterListener(
            new MfaRequirement(false),
            $storage,
            self::createStub(TranslatorInterface::class),
        );
        $listener($this->event(
            $user,
            ['pwd'],
        ));

        $token = $storage->getToken();
        self::assertNotNull($token);
        self::assertContains(
            UserRoles::Board->value,
            $token->getRoleNames(),
        );
        self::assertContains(
            UserRoles::RegisterMemberReadOnly->value,
            $token->getRoleNames(),
        );
    }

    public function testAnOrdinaryMemberKeepsTheirRolesWithoutAnMfaProof(): void
    {
        $user = $this->ordinaryMember();
        $storage = new TokenStorage();
        $storage->setToken(new PostAuthenticationToken(
            $user,
            'main',
            $user->getRoles(),
        ));

        $this->listener($storage)($this->event(
            $user,
            [],
        ));

        $token = $storage->getToken();
        self::assertNotNull($token);
        self::assertEqualsCanonicalizing(
            $user->getRoles(),
            $token->getRoleNames(),
        );
    }

    private function listener(TokenStorage $storage): MfaRoleFilterListener
    {
        return new MfaRoleFilterListener(
            new MfaRequirement(),
            $storage,
            self::createStub(TranslatorInterface::class),
        );
    }

    /**
     * @param list<string> $amr
     */
    private function event(
        User $user,
        array $amr,
        ?TokenInterface $authenticatedToken = null,
    ): LoginSuccessEvent {
        $passport = new SelfValidatingPassport(new UserBadge(
            (string) $user->lidnr,
            static fn (): User => $user,
        ));
        $passport->setAttribute(
            'oidc_token_data',
            ['id_token' => 'token'],
        );
        $passport->setAttribute(
            'oidc_amr',
            $amr,
        );

        return new LoginSuccessEvent(
            self::createStub(AuthenticatorInterface::class),
            $passport,
            $authenticatedToken ?? new PostAuthenticationToken(
                $user,
                'main',
                $user->getRoles(),
            ),
            new Request(),
            null,
            'main',
        );
    }

    private function boardMember(): User
    {
        $member = $this->ordinaryMember()->member;
        $seat = new BoardMember();
        $seat->function = BoardFunctions::Chair;
        $seat->installDate = new DateTimeImmutable('-1 month');
        $member->getBoardInstallations()->add($seat);

        $user = new User();
        $user->lidnr = $member->lidnr;
        $user->member = $member;

        return $user;
    }

    private function ordinaryMember(): User
    {
        $member = new Member();
        $member->lidnr = 4242;
        $member->firstName = 'Test';
        $member->middleName = '';
        $member->lastName = 'Lid';
        $member->type = MembershipTypes::Ordinary;
        $member->birth = new DateTimeImmutable('2000-01-01');
        $member->expiration = new DateTimeImmutable('+1 year');

        $user = new User();
        $user->lidnr = $member->lidnr;
        $user->member = $member;

        return $user;
    }
}
