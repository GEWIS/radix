<?php

declare(strict_types=1);

namespace App\Tests\EventListener\User;

use App\EventListener\User\SudoEnforcementListener;
use App\Security\User\SudoArea;
use App\Security\User\SudoVoter;
use App\Tests\Support\BuildsSudoMode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\DoesNotPerformAssertions;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManager;
use Symfony\Component\Security\Core\Authorization\AuthorizationChecker;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

final class SudoEnforcementListenerTest extends TestCase
{
    use BuildsSudoMode;

    /**
     * @return list<array{string}>
     */
    public static function guardedPaths(): array
    {
        return [
            ['/en/admin'],
            ['/nl/admin'],
            ['/en/admin/users'],
            ['/nl/admin/members/1234/edit'],
            ['/en/user/settings'],
            ['/nl/user/settings/privacy'],
            ['/en/user/security'],
            ['/nl/user/security/mfa/backup-codes'],
            ['/en/company/security'],
            ['/nl/company/security/sessions/terminate-all'],
        ];
    }

    /**
     * @return list<array{string}>
     */
    public static function otherPaths(): array
    {
        return [
            ['/en/'],
            ['/en/company/vacancies'],
            ['/en/_components/UsersOverview'],
            ['/health'],
            ['/api/members'],
            // A user with no grant has to be able to request one.
            ['/en/user/sudo'],
            ['/nl/company/sudo'],
            ['/en/user/login'],
            ['/en/user/forgot-password'],
            ['/nl/company/reset-password'],
            // The navbar's cosmetics switch posts here from every page.
            ['/en/user/cosmetics'],
            // The segment has to be the area itself, not anything that starts the same way.
            ['/en/administration'],
            ['/en/adminfoo/bar'],
            ['/en/user/settingsfoo'],
            ['/de/admin'],
        ];
    }

    #[DataProvider('guardedPaths')]
    public function testAGuardedAreaIsRefusedWithoutAGrant(string $path): void
    {
        $event = $this->event($path);

        try {
            $this->listener(false)($event);
        } catch (AccessDeniedException $exception) {
            self::assertSame(
                [SudoVoter::ATTRIBUTE],
                $exception->getAttributes(),
            );

            return;
        }

        self::fail('A guarded area was reachable without a sudo grant.');
    }

    #[DataProvider('guardedPaths')]
    #[DoesNotPerformAssertions]
    public function testAGrantLetsAGuardedAreaThrough(string $path): void
    {
        $this->listener(true)($this->event($path));
    }

    #[DataProvider('otherPaths')]
    #[DoesNotPerformAssertions]
    public function testEverythingElseIsLeftAlone(string $path): void
    {
        $this->listener(false)($this->event($path));
    }

    /**
     * Symfony's ExceptionListener only starts the re-authentication when the denial carries a vote that asked for
     * one, so the listener has to pass the decision to the authorization checker.
     */
    public function testTheRefusalCarriesTheVoteThatAsksForReAuthentication(): void
    {
        $tokenStorage = $this->tokenStorage('8000');
        $authorizationChecker = new AuthorizationChecker(
            $tokenStorage,
            new AccessDecisionManager([
                new SudoVoter($this->sudoMode(
                    $this->session(),
                    $tokenStorage,
                )),
            ]),
        );
        $listener = new SudoEnforcementListener(
            $authorizationChecker,
            new SudoArea('en|nl'),
        );

        try {
            $listener($this->event('/en/admin'));
        } catch (AccessDeniedException $exception) {
            $decision = $exception->getAccessDecision();
            self::assertNotNull($decision);
            self::assertNotEmpty($decision->votes);
            self::assertSame(
                SudoVoter::ATTRIBUTE,
                $decision->votes[0]->reAuthenticationAttribute,
            );

            return;
        }

        self::fail('A guarded area was reachable without a sudo grant.');
    }

    /**
     * A fragment is not a request of its own; the grant was already checked on the main request it was rendered for.
     */
    #[DoesNotPerformAssertions]
    public function testASubRequestIsLeftAlone(): void
    {
        $this->listener(false)(
            $this->event(
                '/en/admin/users',
                HttpKernelInterface::SUB_REQUEST,
            ),
        );
    }

    private function listener(bool $granted): SudoEnforcementListener
    {
        $authorizationChecker = self::createStub(AuthorizationCheckerInterface::class);
        $authorizationChecker->method('isGranted')->willReturn($granted);

        return new SudoEnforcementListener(
            $authorizationChecker,
            new SudoArea('en|nl'),
        );
    }

    private function event(
        string $path,
        int $type = HttpKernelInterface::MAIN_REQUEST,
    ): RequestEvent {
        return new RequestEvent(
            self::createStub(HttpKernelInterface::class),
            Request::create($path),
            $type,
        );
    }
}
