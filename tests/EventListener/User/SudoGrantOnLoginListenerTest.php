<?php

declare(strict_types=1);

namespace App\Tests\EventListener\User;

use App\Entity\Association\BoardMember;
use App\Entity\Association\Member;
use App\Entity\Register\Enums\BoardFunctions;
use App\Entity\Register\Enums\MembershipTypes;
use App\Entity\User\User;
use App\EventListener\User\SudoGrantOnLoginListener;
use App\Monolog\Processor\RequestIdProcessor;
use App\Repository\User\SecurityLogRepository;
use App\Security\User\MfaRequirement;
use App\Security\User\SudoMode;
use App\Security\User\UserAgentParser;
use App\Service\User\SecurityEventLogger;
use App\Tests\Support\BuildsSudoMode;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authentication\AuthenticationMethod;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Authenticator\AuthenticatorInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;
use Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;

final class SudoGrantOnLoginListenerTest extends TestCase
{
    use BuildsSudoMode;

    private const int NOW = 1_797_883_200;

    public function testAFreshOidcLoginGrantsTheSudoMode(): void
    {
        $sudoMode = $this->sudoModeOn();

        $this->listener($sudoMode)($this->oidcEvent(self::NOW));

        self::assertTrue($sudoMode->isActive());
    }

    public function testAStaleOidcLoginGrantsNothing(): void
    {
        $sudoMode = $this->sudoModeOn();

        $this->listener($sudoMode)($this->oidcEvent(self::NOW - 3600));

        self::assertFalse($sudoMode->isActive());
    }

    public function testALoginWithoutAnAuthenticationTimeGrantsNothing(): void
    {
        $sudoMode = $this->sudoModeOn();
        $passport = $this->passport(
            new InMemoryUser(
                '8025',
                null,
            ),
            ['oidc_token_data' => ['id_token' => 'token']],
        );

        $this->listener($sudoMode)($this->event($passport));

        self::assertFalse($sudoMode->isActive());
    }

    public function testAProtectedAccountNeedsAnMfaClaimToGetSudo(): void
    {
        $user = $this->protectedUser();
        $sudoMode = $this->sudoModeOn();

        $this->listener($sudoMode)($this->oidcEvent(
            self::NOW,
            $user,
            ['pwd'],
        ));
        self::assertFalse($sudoMode->isActive());

        $this->listener($sudoMode)($this->oidcEvent(
            self::NOW,
            $user,
            [
                'pwd',
                'mfa',
            ],
        ));
        self::assertTrue($sudoMode->isActive());
    }

    public function testACarriedMfaProofFromTheSessionSatisfiesTheRequirement(): void
    {
        $user = $this->protectedUser();
        $sudoMode = $this->sudoModeOn();
        $token = new PostAuthenticationToken(
            $user,
            'main',
            $user->getRoles(),
        );
        $token->setAuthenticationProofs([
            AuthenticationMethod::MULTIPLE_FACTORS => self::NOW,
        ]);

        $this->listener($sudoMode)($this->oidcEvent(
            self::NOW,
            $user,
            ['pwd'],
            authenticatedToken: $token,
        ));

        self::assertTrue($sudoMode->isActive());
    }

    public function testDisabledMfaEnforcementGrantsSudoWithoutMfaForAProtectedAccount(): void
    {
        $user = $this->protectedUser();
        $sudoMode = $this->sudoModeOn();

        $this->listener(
            $sudoMode,
            false,
        )($this->oidcEvent(
            self::NOW,
            $user,
            ['pwd'],
        ));

        self::assertTrue($sudoMode->isActive());
    }

    public function testTheApiFirewallGrantsNothing(): void
    {
        $sudoMode = $this->sudoModeOn();

        $this->listener($sudoMode)($this->oidcEvent(
            self::NOW,
            firewallName: 'api',
        ));

        self::assertFalse($sudoMode->isActive());
    }

    public function testANonOidcLoginGrantsNothing(): void
    {
        $sudoMode = $this->sudoModeOn();

        $this->listener($sudoMode)($this->event($this->passport(
            new InMemoryUser(
                '8025',
                null,
            ),
        )));

        self::assertFalse($sudoMode->isActive());
    }

    /**
     * @param list<string> $amr
     */
    private function oidcEvent(
        int $authTime,
        ?User $user = null,
        array $amr = ['pwd'],
        string $firewallName = 'main',
        ?TokenInterface $authenticatedToken = null,
    ): LoginSuccessEvent {
        $passport = $this->passport(
            $user ?? new InMemoryUser(
                '8025',
                null,
            ),
            [
                'oidc_token_data' => ['id_token' => 'token'],
                'oidc_auth_time' => $authTime,
                'oidc_amr' => $amr,
            ],
        );

        return $this->event(
            $passport,
            $firewallName,
            $authenticatedToken,
        );
    }

    /**
     * @param array<string, mixed> $attributes
     */
    private function passport(
        UserInterface $user,
        array $attributes = [],
    ): Passport {
        $passport = new SelfValidatingPassport(new UserBadge(
            '8025',
            static fn (string $identifier): UserInterface => $user,
        ));
        foreach ($attributes as $name => $value) {
            $passport->setAttribute(
                $name,
                $value,
            );
        }

        return $passport;
    }

    private function protectedUser(): User
    {
        $member = new Member();
        $member->lidnr = 4242;
        $member->firstName = 'Test';
        $member->middleName = '';
        $member->lastName = 'Lid';
        $member->type = MembershipTypes::Ordinary;
        $member->birth = new DateTimeImmutable('2000-01-01');
        $member->expiration = new DateTimeImmutable('+1 year');
        $seat = new BoardMember();
        $seat->function = BoardFunctions::Chair;
        $seat->installDate = new DateTimeImmutable('-1 month');
        $member->getBoardInstallations()->add($seat);

        $user = new User();
        $user->lidnr = $member->lidnr;
        $user->member = $member;

        return $user;
    }

    private function sudoModeOn(): SudoMode
    {
        return $this->sudoMode(
            $this->session(),
            $this->tokenStorage(
                '8025',
                'main',
            ),
            'main',
        );
    }

    private function listener(
        SudoMode $sudoMode,
        bool $mfaEnforced = true,
    ): SudoGrantOnLoginListener {
        $clock = self::createStub(ClockInterface::class);
        $clock->method('now')->willReturn(
            new DateTimeImmutable()->setTimestamp(self::NOW),
        );

        return new SudoGrantOnLoginListener(
            $sudoMode,
            new MfaRequirement($mfaEnforced),
            $this->securityEvents(),
            $clock,
            300,
        );
    }

    private function securityEvents(): SecurityEventLogger
    {
        return new SecurityEventLogger(
            self::createStub(SecurityLogRepository::class),
            new RequestStack(),
            new UserAgentParser(),
            self::createStub(TokenStorageInterface::class),
            new RequestIdProcessor(),
            self::createStub(ClockInterface::class),
            self::createStub(LoggerInterface::class),
        );
    }

    private function event(
        Passport $passport,
        string $firewallName = 'main',
        ?TokenInterface $authenticatedToken = null,
    ): LoginSuccessEvent {
        return new LoginSuccessEvent(
            self::createStub(AuthenticatorInterface::class),
            $passport,
            $authenticatedToken ?? self::createStub(TokenInterface::class),
            new Request(),
            null,
            $firewallName,
        );
    }
}
