<?php

declare(strict_types=1);

namespace App\Tests\Integration\Controller\User;

use App\Entity\User\User;
use App\EventListener\User\SessionLifetimeListener;
use App\Security\User\SudoReAuthenticationEntryPoint;
use App\Tests\Integration\DatabaseTestCase;
use App\Tests\Support\SignsInThroughTheKernel;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

use function serialize;
use function time;

final class OidcAuthenticationTest extends DatabaseTestCase
{
    use SignsInThroughTheKernel;

    public function testTheLoginPageOffersOnlyTheProviderSignIn(): void
    {
        $response = self::getContainer()->get('http_kernel')->handle(
            Request::create('/en/user/login'),
        );

        self::assertSame(
            Response::HTTP_OK,
            $response->getStatusCode(),
        );
        $html = (string) $response->getContent();
        self::assertStringContainsString(
            '/oidc/start',
            $html,
        );
        self::assertStringNotContainsString(
            'name="_password"',
            $html,
        );
    }

    public function testAProtectedPageSendsAnAnonymousVisitorToTheLoginPage(): void
    {
        $response = self::getContainer()->get('http_kernel')->handle(
            Request::create('/en/admin/pages'),
        );

        self::assertInstanceOf(
            RedirectResponse::class,
            $response,
        );
        self::assertSame(
            '/en/user/login',
            $response->getTargetUrl(),
        );
    }

    public function testAnExpiredSessionIsClearedAndSentToTheLoginPage(): void
    {
        $user = $this->user();
        $session = $this->newSession();
        $session->set(
            '_security_main',
            serialize(new UsernamePasswordToken(
                $user,
                'main',
                $user->getRoles(),
            )),
        );
        $session->set(
            SessionLifetimeListener::SESSION_KEY,
            time() - 2_592_000,
        );
        $session->save();
        $request = Request::create('/en/');
        $request->cookies->set(
            $session->getName(),
            $session->getId(),
        );

        $response = self::getContainer()->get('http_kernel')->handle($request);

        self::assertInstanceOf(
            RedirectResponse::class,
            $response,
        );
        self::assertSame(
            '/en/user/login',
            $response->getTargetUrl(),
        );
    }

    public function testSudoCompletionWithoutPendingReauthenticationGoesHome(): void
    {
        $request = Request::create('/en/user/sudo/complete');
        foreach ($this->signedInCookies($this->user()) as $name => $value) {
            $request->cookies->set(
                $name,
                $value,
            );
        }

        $response = self::getContainer()->get('http_kernel')->handle($request);

        self::assertInstanceOf(
            RedirectResponse::class,
            $response,
        );
        self::assertStringEndsWith(
            '/en/',
            $response->getTargetUrl(),
        );
    }

    public function testSudoCompletionReturnsToTheStashedPage(): void
    {
        $session = $this->sessionWithPending('/en/user/settings/general');
        $request = Request::create('/en/user/sudo/complete');
        $request->cookies->set(
            $session->getName(),
            $session->getId(),
        );

        $response = self::getContainer()->get('http_kernel')->handle($request);

        self::assertInstanceOf(
            RedirectResponse::class,
            $response,
        );
        self::assertSame(
            '/en/user/settings/general',
            $response->getTargetUrl(),
        );
    }

    public function testSudoReauthenticationWithoutPendingGoesToSettings(): void
    {
        $request = Request::create('/en/user/sudo/reauth');
        foreach ($this->signedInCookies($this->user()) as $name => $value) {
            $request->cookies->set(
                $name,
                $value,
            );
        }

        $response = self::getContainer()->get('http_kernel')->handle($request);

        self::assertInstanceOf(
            RedirectResponse::class,
            $response,
        );
        self::assertStringEndsWith(
            '/en/user/settings',
            $response->getTargetUrl(),
        );
    }

    private function sessionWithPending(string $next): SessionInterface
    {
        $session = $this->newSession();
        $user = $this->user();
        $session->set(
            '_security_main',
            serialize(new UsernamePasswordToken(
                $user,
                'main',
                $user->getRoles(),
            )),
        );
        $session->set(
            SudoReAuthenticationEntryPoint::SESSION_KEY,
            [
                'next' => $next,
                'stash' => null,
            ],
        );
        $session->save();

        return $session;
    }

    private function user(): User
    {
        $user = $this->entityManager->getRepository(User::class)->find(8000);
        self::assertInstanceOf(
            User::class,
            $user,
        );

        return $user;
    }
}
