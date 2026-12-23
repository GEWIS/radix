<?php

declare(strict_types=1);

namespace App\Service\Application;

use App\Entity\User\Enums\UserRoles;
use App\Security\User\Firewall;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Bundle\SecurityBundle\Security\FirewallMap;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Mercure\Authorization;
use Symfony\Component\Mercure\Exception\RuntimeException as MercureRuntimeException;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * What the browser making this request may receive over Mercure, and the single cookie that grants it.
 */
final class RealtimeAuthorization implements RealtimeRevoker
{
    public function __construct(
        private readonly Security $security,
        private readonly RequestStack $requestStack,
        #[Autowire(service: 'security.firewall.map')]
        private readonly FirewallMap $firewallMap,
        private readonly Authorization $authorization,
        private readonly RealtimeTopics $topics,
    ) {
    }

    /**
     * @return string[]
     */
    public function topics(): array
    {
        $topics = [RealtimeTopics::PUBLIC];

        if (!$this->security->isGranted('IS_AUTHENTICATED_FULLY')) {
            return $topics;
        }

        // What every member is shown at once, such as the infimum being rotated.
        if ($this->security->isGranted(UserRoles::User->value)) {
            $topics[] = RealtimeTopics::MEMBERS;
        }

        $user = $this->security->getUser();
        $request = $this->requestStack->getMainRequest();
        if (
            !$user instanceof UserInterface
            || null === $request
        ) {
            return $topics;
        }

        $firewall = $this->firewallMap->getFirewallConfig($request)?->getName();
        if (null === $firewall) {
            return $topics;
        }

        $topics[] = $this->topics->user(
            $firewall,
            $user->getUserIdentifier(),
        );

        if (
            $request->hasSession()
            && $request->getSession()->isStarted()
        ) {
            $topics[] = $this->topics->session(
                $firewall,
                $request->getSession()->getId(),
            );
        }

        return $topics;
    }

    /**
     * A browser has one cookie, so this has to return the same grants whatever page sets it; a page-scoped grant was
     * removed again by the next tab to render a page without it. Templates, so one grant covers every id.
     *
     * @return string[]
     */
    public function grants(): array
    {
        $topics = $this->topics();

        if ($this->security->isGranted(UserRoles::Board->value)) {
            $topics[] = 'photo/album/{album}/cover';
            $topics[] = 'frontpage/page-images/{page}';
            $topics[] = 'frontpage/page-images/pending/{run}';
        }

        // Career descriptions are uploaded by the committee. A C4 member is not a board member, so this grant
        // follows that role rather than the board roles above.
        if ($this->security->isGranted(UserRoles::CompanyAdmin->value)) {
            $topics[] = 'career/content-images/{company}';
            $topics[] = 'career/content-images/pending/{run}';
        }

        return $topics;
    }

    /**
     * @param string[] $topics
     */
    public function authorize(array $topics): void
    {
        $request = $this->requestStack->getMainRequest();
        if (null === $request) {
            return;
        }

        try {
            $this->authorization->setCookie(
                $request,
                $topics,
            );
        } catch (MercureRuntimeException) {
            // Thrown when the hub is on a different host than the request (a hostless request under test, or a
            // misconfigured hub). Leave realtime off for this page rather than failing the whole render.
        }
    }

    /**
     * Reaches only the browser making this request. A device signed out from elsewhere keeps its cookie until the
     * lifetime in `config/packages/mercure.yaml` runs out.
     */
    public function revoke(): void
    {
        $request = $this->requestStack->getMainRequest();
        if (null === $request) {
            return;
        }

        try {
            $this->authorization->clearCookie($request);
        } catch (MercureRuntimeException) {
            // As in authorize().
        }
    }

    public function grantRoute(): string
    {
        $request = $this->requestStack->getMainRequest();
        $firewall = null === $request
            ? null
            : $this->firewallMap->getFirewallConfig($request)?->getName();

        return (Firewall::tryFrom($firewall ?? '') ?? Firewall::Main)->realtimeGrantRoute();
    }
}
