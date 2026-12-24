<?php

declare(strict_types=1);

namespace App\Tests\Security\User;

use App\Security\User\SudoReAuthenticationEntryPoint;
use App\Tests\Support\BuildsSudoMode;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security\FirewallConfig;
use Symfony\Bundle\SecurityBundle\Security\FirewallMap;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;

use function json_decode;
use function strval;

/**
 * The three shapes a refused request receives, and the return address kept for after the identity provider sends the
 * member back.
 */
final class SudoReAuthenticationEntryPointTest extends TestCase
{
    use BuildsSudoMode;

    public function testANavigationIsRedirectedToTheReauthenticationRoute(): void
    {
        $request = $this->request('/en/admin/pages/1/edit');
        $response = $this->refuse($request);

        self::assertInstanceOf(
            RedirectResponse::class,
            $response,
        );
        self::assertSame(
            '/en/user/sudo/reauth',
            $response->getTargetUrl(),
        );
        $this->assertPending(
            $request,
            '/en/admin/pages/1/edit',
        );
    }

    /**
     * A component address renders a component and not a page, so returning to it would leave the user looking at one
     * on its own. `X-Live-Url` is the page the component is on.
     */
    public function testALiveComponentIsRedirectedAndReturnsToThePageItIsOn(): void
    {
        $request = $this->request(
            '/en/_components/Activity:Admin:SignupOverview/sendTest',
            'POST',
        );
        $request->attributes->set(
            '_live_component',
            'Activity:Admin:SignupOverview',
        );
        $request->headers->set(
            'X-Live-Url',
            '/en/admin/activities/45/signups',
        );

        $response = $this->refuse($request);

        self::assertInstanceOf(
            RedirectResponse::class,
            $response,
        );
        self::assertSame(
            '/en/user/sudo/reauth',
            $response->getTargetUrl(),
        );
        $this->assertPending(
            $request,
            '/en/admin/activities/45/signups',
        );
    }

    public function testARequestTheBrowserMadeForItselfReceivesAStatusItCanTest(): void
    {
        $request = $this->request(
            '/en/admin/meetings/AV/42/documents/upload',
            'POST',
        );
        $request->headers->set(
            'X-Requested-With',
            'XMLHttpRequest',
        );
        $request->headers->set(
            'Referer',
            'http://localhost/en/admin/meetings/AV/42',
        );

        $response = $this->refuse($request);

        self::assertInstanceOf(
            JsonResponse::class,
            $response,
        );
        self::assertSame(
            Response::HTTP_UNAUTHORIZED,
            $response->getStatusCode(),
        );

        $payload = json_decode(
            strval($response->getContent()),
            true,
        );
        self::assertIsArray($payload);
        self::assertSame(
            'sudo_required',
            $payload['error'],
        );
        self::assertSame(
            '/en/user/sudo/reauth',
            $payload['confirmUrl'],
        );
        $this->assertPending(
            $request,
            '/en/admin/meetings/AV/42',
        );
    }

    /**
     * A referer from another host is not a page of this site, so the refused address is used instead.
     */
    public function testARefererFromAnotherHostIsNotFollowed(): void
    {
        $request = $this->request('/en/admin/pages/1/edit');
        $request->headers->set(
            'Referer',
            'https://example.org/en/elsewhere',
        );
        $request->headers->set(
            'X-Requested-With',
            'XMLHttpRequest',
        );

        $this->refuse($request);

        $this->assertPending(
            $request,
            '/en/admin/pages/1/edit',
        );
    }

    /**
     * A referer without a path names no page to return to.
     */
    public function testARefererWithoutAPathIsNotFollowed(): void
    {
        $request = $this->request('/en/admin/pages/1/edit');
        $request->headers->set(
            'Referer',
            'http://localhost',
        );
        $request->headers->set(
            'X-Requested-With',
            'XMLHttpRequest',
        );

        $this->refuse($request);

        $this->assertPending(
            $request,
            '/en/admin/pages/1/edit',
        );
    }

    /**
     * The query of the page the user came from belongs in the address they return to.
     */
    public function testTheRefererQueryIsCarriedIntoTheReturnAddress(): void
    {
        $request = $this->request('/en/admin/pages/1/edit');
        $request->headers->set(
            'Referer',
            'http://localhost/en/pages?tab=2',
        );
        $request->headers->set(
            'X-Requested-With',
            'XMLHttpRequest',
        );

        $response = $this->refuse($request);

        self::assertSame(
            '/en/user/sudo/reauth',
            $this->confirmUrl($response),
        );
        $this->assertPending(
            $request,
            '/en/pages?tab=2',
        );
    }

    private function request(
        string $uri,
        string $method = 'GET',
    ): Request {
        $request = Request::create(
            $uri,
            $method,
        );
        $request->setSession($this->session());

        return $request;
    }

    private function assertPending(
        Request $request,
        string $next,
    ): void {
        $pending = $request->getSession()->get(SudoReAuthenticationEntryPoint::SESSION_KEY);
        self::assertIsArray($pending);
        self::assertSame(
            $next,
            $pending['next'],
        );
    }

    private function confirmUrl(Response $response): string
    {
        self::assertInstanceOf(
            JsonResponse::class,
            $response,
        );

        $payload = json_decode(
            strval($response->getContent()),
            true,
        );
        self::assertIsArray($payload);

        return strval($payload['confirmUrl']);
    }

    private function refuse(Request $request): Response
    {
        $tokenStorage = $this->tokenStorage('8025');
        $token = $tokenStorage->getToken();
        self::assertInstanceOf(
            TokenInterface::class,
            $token,
        );

        $urlGenerator = self::createStub(UrlGeneratorInterface::class);
        $urlGenerator->method('generate')->willReturn('/en/user/sudo/reauth');

        $firewallMap = self::createStub(FirewallMap::class);
        $firewallMap->method('getFirewallConfig')->willReturn(new FirewallConfig(
            'main',
            'security.user_checker',
        ));

        $entryPoint = new SudoReAuthenticationEntryPoint(
            $urlGenerator,
            $firewallMap,
            $this->sudoStash(
                $request->getSession(),
                $tokenStorage,
            ),
        );

        return $entryPoint->startReAuthentication(
            $request,
            $token,
        );
    }
}
