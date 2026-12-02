<?php

declare(strict_types=1);

namespace App\Security\User;

use LogicException;
use Symfony\Bundle\SecurityBundle\Security\FirewallMap;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Http\EntryPoint\ReAuthenticationEntryPointInterface;
use Symfony\Component\Security\Http\SecurityRequestAttributes;

use function is_array;
use function is_string;
use function parse_url;
use function str_starts_with;

/**
 * Starts a sudo confirmation when a voter denies the `SUDO` attribute.
 *
 * Symfony's per-firewall `ExceptionListener` calls this when a vote requests a re-authentication, which is why a
 * refusal only has to carry an `AccessDecision`; {@see SudoVoter} adds the request to the vote. The custom prompt is
 * kept rather than the login form because it asks for the password and, where the account has it, the second factor
 * on one page, and it can re-run the write that was refused.
 *
 * A request issued by script receives a different response, because `fetch` follows a redirect transparently and
 * returns the confirmation page to a caller expecting a result. A live component is the exception: it acts on a
 * redirect and renders anything else into an overlay.
 *
 * The refused write is kept first ({@see SudoStash}), because this is the last place that has it, and the id it is
 * found again by goes to the prompt beside the address to return to.
 */
final readonly class SudoReAuthenticationEntryPoint implements ReAuthenticationEntryPointInterface
{
    public function __construct(
        private UrlGeneratorInterface $urlGenerator,
        #[Autowire(service: 'security.firewall.map')]
        private FirewallMap $firewallMap,
        private SudoStash $stash,
    ) {
    }

    public function startReAuthentication(
        Request $request,
        TokenInterface $token,
    ): Response {
        $firewall = $this->firewallMap->getFirewallConfig($request)?->getName();
        $confirmRoute = null === $firewall
            ? null
            : Firewall::tryFrom($firewall)?->sudoConfirmRoute();
        if (null === $confirmRoute) {
            throw new LogicException(
                'The sudo re-authentication entry point is configured on a firewall without a sudo confirmation route.',
            );
        }

        // A redirect ends this request, so the page it sends the user to would otherwise not know what was asked.
        $attribute = $request->attributes->get(SecurityRequestAttributes::RE_AUTHENTICATION_ATTRIBUTE);
        if (
            is_string($attribute)
            && $request->hasSession()
        ) {
            $request->getSession()->set(
                SecurityRequestAttributes::RE_AUTHENTICATION_ATTRIBUTE,
                $attribute,
            );
        }

        // Before the response, because the request is what is kept and this is the last place that has it.
        $parameters = ['next' => $this->pageFor($request)];
        $stashed = $this->stash->stash($request);
        if (null !== $stashed) {
            $parameters['stash'] = $stashed;
        }

        $confirmUrl = $this->urlGenerator->generate(
            $confirmRoute,
            $parameters,
        );

        if (
            $this->isBackgroundRequest($request)
            && !$this->isLiveComponentRequest($request)
        ) {
            return new JsonResponse(
                [
                    'error' => 'sudo_required',
                    'confirmUrl' => $confirmUrl,
                ],
                Response::HTTP_UNAUTHORIZED,
            );
        }

        return new RedirectResponse($confirmUrl);
    }

    /**
     * Whether the request was issued by script rather than by a navigation.
     */
    private function isBackgroundRequest(Request $request): bool
    {
        return $request->isXmlHttpRequest()
            || $request->headers->has('X-Live-Url');
    }

    /** `_live_component` is a parameter of the one route every component action is matched to. */
    private function isLiveComponentRequest(Request $request): bool
    {
        return $request->attributes->has('_live_component');
    }

    /**
     * The page to return to once the grant is given.
     *
     * For a navigation that is the address that was refused. A request the browser made for itself is not a page and
     * returning to it would render a component or a JSON endpoint on its own, so the page it was made from is used
     * instead: a live component states it in `X-Live-Url`, and everything else in `Referer`. The value is checked
     * again where it is read, so an address of another site collapses to the site root rather than being followed.
     */
    private function pageFor(Request $request): string
    {
        if (!$this->isBackgroundRequest($request)) {
            return $request->getRequestUri();
        }

        $live = $request->headers->get('X-Live-Url');
        if (
            null !== $live
            && str_starts_with(
                $live,
                '/',
            )
            && !str_starts_with(
                $live,
                '//',
            )
        ) {
            return $live;
        }

        $referer = $request->headers->get('Referer');
        if (null === $referer) {
            return $request->getRequestUri();
        }

        $parts = parse_url($referer);
        if (
            !is_array($parts)
            || ($parts['host'] ?? null) !== $request->getHost()
            || !is_string($parts['path'] ?? null)
        ) {
            return $request->getRequestUri();
        }

        return $parts['path'] . (is_string($parts['query'] ?? null) ? '?' . $parts['query'] : '');
    }
}
