<?php

declare(strict_types=1);

namespace App\Tests\Security\User;

use App\Security\User\SudoReAuthenticationEntryPoint;
use App\Security\User\SudoVoter;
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
use Symfony\Component\Security\Http\SecurityRequestAttributes;

use function http_build_query;
use function json_decode;
use function strval;

/**
 * The three shapes a refused request receives, and the page each one returns to.
 *
 * A navigation is redirected. A request the browser made for itself receives a 401 it can test, because `fetch`
 * follows a redirect and would report the confirmation page as a result. A live component is redirected again, but
 * for the opposite reason: it renders the body of anything it does not recognise into an overlay, and a redirect is
 * what it recognises.
 */
final class SudoReAuthenticationEntryPointTest extends TestCase
{
    use BuildsSudoMode;

    public function testANavigationIsRedirectedBackToTheAddressItWasRefusedAt(): void
    {
        $request = $this->request('/en/admin/pages/1/edit');
        $response = $this->refuse($request);

        self::assertInstanceOf(
            RedirectResponse::class,
            $response,
        );
        self::assertStringContainsString(
            'next=%2Fen%2Fadmin%2Fpages%2F1%2Fedit',
            $response->getTargetUrl(),
        );
        self::assertSame(
            SudoVoter::ATTRIBUTE,
            $request->getSession()->get(SecurityRequestAttributes::RE_AUTHENTICATION_ATTRIBUTE),
        );
    }

    /**
     * A component address renders a component and not a page, so returning to it would leave the user looking at one
     * on its own. `X-Live-Url` is the page the component is on.
     */
    public function testALiveComponentIsRedirectedBackToThePageItIsOn(): void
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

        // A redirect rather than the 401 a background request would receive, because LiveComponentSubscriber turns
        // one into the 204 the component acts on and renders anything else into an overlay.
        self::assertInstanceOf(
            RedirectResponse::class,
            $response,
        );
        self::assertStringContainsString(
            'next=%2Fen%2Fadmin%2Factivities%2F45%2Fsignups',
            $response->getTargetUrl(),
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
        self::assertStringContainsString(
            'next=%2Fen%2Fadmin%2Fmeetings%2FAV%2F42',
            strval($payload['confirmUrl']),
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

        $response = $this->refuse($request);

        self::assertStringContainsString(
            'next=%2Fen%2Fadmin%2Fpages%2F1%2Fedit',
            $this->confirmUrl($response),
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

        $response = $this->refuse($request);

        self::assertStringContainsString(
            'next=%2Fen%2Fadmin%2Fpages%2F1%2Fedit',
            $this->confirmUrl($response),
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

        self::assertStringContainsString(
            'next=%2Fen%2Fpages%3Ftab%3D2',
            $this->confirmUrl($response),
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
        $request->attributes->set(
            SecurityRequestAttributes::RE_AUTHENTICATION_ATTRIBUTE,
            SudoVoter::ATTRIBUTE,
        );

        return $request;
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
        $urlGenerator->method('generate')->willReturnCallback(
            static function (string $route, array $parameters = []): string {
                return '/en/user/sudo?' . http_build_query($parameters);
            },
        );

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
