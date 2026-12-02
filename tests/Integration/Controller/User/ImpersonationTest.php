<?php

declare(strict_types=1);

namespace App\Tests\Integration\Controller\User;

use App\Entity\User\User;
use App\Tests\Integration\DatabaseTestCase;
use App\Tests\Support\SignsInThroughTheKernel;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\SwitchUserToken;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

use function str_repeat;

/**
 * Starting and ending an impersonation through the dedicated endpoint.
 *
 * The endpoint is handled by the firewall, so the requests are dispatched through the kernel rather than by calling a
 * controller. The signed-in cookies include the sudo grant the endpoint requires; the session and remember-me values
 * rotate on every request, so the cookies a response sets are carried into the next one.
 */
final class ImpersonationTest extends DatabaseTestCase
{
    use SignsInThroughTheKernel;

    private const int ADMIN = 8000;
    private const int TARGET = 8010;

    public function testAnAdministratorCanImpersonateAMember(): void
    {
        $cookies = $this->signedInCookies($this->user(self::ADMIN));

        $response = $this->switchUser(
            $cookies,
            (string) self::TARGET,
        );

        self::assertSame(
            Response::HTTP_FOUND,
            $response->getStatusCode(),
        );
        self::assertStringEndsWith(
            '/en',
            self::redirectTarget($response),
        );
        $token = $this->token();
        self::assertInstanceOf(
            SwitchUserToken::class,
            $token,
        );
        self::assertSame(
            (string) self::TARGET,
            $token->getUserIdentifier(),
        );
    }

    public function testTheEndpointRequiresTheSudoGrant(): void
    {
        $cookies = $this->signedInCookies(
            $this->user(self::ADMIN),
            sudo: false,
        );

        $response = $this->switchUser(
            $cookies,
            (string) self::TARGET,
        );

        self::assertSame(
            Response::HTTP_FOUND,
            $response->getStatusCode(),
        );
        self::assertStringContainsString(
            '/en/user/sudo',
            self::redirectTarget($response),
        );
        self::assertNotInstanceOf(
            SwitchUserToken::class,
            $this->token(),
        );
    }

    public function testADeletedAccountCannotBeImpersonated(): void
    {
        $target = $this->user(self::TARGET);
        $target->member->deleted = true;
        $this->entityManager->flush();

        $cookies = $this->signedInCookies($this->user(self::ADMIN));

        $response = $this->switchUser(
            $cookies,
            (string) self::TARGET,
        );

        self::assertSame(
            Response::HTTP_FORBIDDEN,
            $response->getStatusCode(),
        );
        self::assertNotInstanceOf(
            SwitchUserToken::class,
            $this->token(),
        );
    }

    public function testTheEndpointRefusesARequestWithoutAValidCsrfToken(): void
    {
        $cookies = $this->signedInCookies($this->user(self::ADMIN));

        $response = $this->switchUser(
            $cookies,
            (string) self::TARGET,
            [
                '_csrf_token' => str_repeat(
                    'x',
                    24,
                ),
            ],
            ['HTTP_SEC_FETCH_SITE' => 'cross-site'],
        );

        self::assertSame(
            Response::HTTP_FORBIDDEN,
            $response->getStatusCode(),
        );
        self::assertNotInstanceOf(
            SwitchUserToken::class,
            $this->token(),
        );
    }

    public function testEndingAnImpersonationReturnsToTheAdministrator(): void
    {
        $cookies = $this->signedInCookies($this->user(self::ADMIN));
        $response = $this->switchUser(
            $cookies,
            (string) self::TARGET,
        );
        $cookies = $this->withResponseCookies(
            $response,
            $cookies,
        );

        $response = $this->switchUser(
            $cookies,
            '_exit',
        );

        self::assertSame(
            Response::HTTP_FOUND,
            $response->getStatusCode(),
        );
        self::assertStringEndsWith(
            '/en',
            self::redirectTarget($response),
        );
        $token = $this->token();
        self::assertNotInstanceOf(
            SwitchUserToken::class,
            $token,
        );
        self::assertNotNull($token);
        self::assertSame(
            (string) self::ADMIN,
            $token->getUserIdentifier(),
        );
    }

    public function testTheParameterNoLongerSwitchesOnAnotherAddress(): void
    {
        $cookies = $this->signedInCookies($this->user(self::ADMIN));

        $request = Request::create(
            '/en',
            'POST',
            [
                '_impersonate' => (string) self::TARGET,
                '_csrf_token' => 'csrf-token',
            ],
            $cookies,
            server: ['HTTP_SEC_FETCH_SITE' => 'same-origin'],
        );

        $kernel = self::$kernel;
        self::assertInstanceOf(
            HttpKernelInterface::class,
            $kernel,
        );
        $kernel->handle(
            $request,
            HttpKernelInterface::MAIN_REQUEST,
            true,
        );

        self::assertNotInstanceOf(
            SwitchUserToken::class,
            $this->token(),
        );
    }

    /**
     * @param array<string, string> $cookies
     * @param array<string, string> $body
     * @param array<string, string> $server
     */
    private function switchUser(
        array $cookies,
        string $identifier,
        array $body = [],
        array $server = [],
    ): Response {
        $request = Request::create(
            '/en/admin/impersonate',
            'POST',
            [
                '_impersonate' => $identifier,
                '_target_path' => '/en',
                '_csrf_token' => 'csrf-token',
            ] + $body,
            $cookies,
            server: $server + ['HTTP_SEC_FETCH_SITE' => 'same-origin'],
        );

        $kernel = self::$kernel;
        self::assertInstanceOf(
            HttpKernelInterface::class,
            $kernel,
        );

        try {
            return $kernel->handle(
                $request,
                HttpKernelInterface::MAIN_REQUEST,
                true,
            );
        } catch (AccessDeniedException) {
            return new Response(
                '',
                Response::HTTP_FORBIDDEN,
            );
        }
    }

    /**
     * @param array<string, string> $cookies
     *
     * @return array<string, string>
     */
    private function withResponseCookies(
        Response $response,
        array $cookies,
    ): array {
        foreach ($response->headers->getCookies() as $cookie) {
            $value = $cookie->getValue();
            if (
                null === $value
                || '' === $value
            ) {
                unset($cookies[$cookie->getName()]);

                continue;
            }

            $cookies[$cookie->getName()] = $value;
        }

        return $cookies;
    }

    private function token(): ?TokenInterface
    {
        return self::getContainer()->get(TokenStorageInterface::class)->getToken();
    }

    private function user(int $lidnr): User
    {
        $user = $this->entityManager->getRepository(User::class)->find($lidnr);
        self::assertInstanceOf(
            User::class,
            $user,
        );

        return $user;
    }
}
