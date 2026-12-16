<?php

declare(strict_types=1);

namespace App\Service\Education;

use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Only ever used to widen access to course material, and this should stay the exception: an address is weak grounds
 * for granting access. The one other place that reads one ({@see \App\Service\Register\RegistrationService} for the
 * July sign-up window) only ever restricts access with it, which is why it refuses what it cannot establish and this
 * refuses nothing.
 */
final readonly class CampusNetworkChecker
{
    /**
     * @param string[] $tueRanges subnets in CIDR notation
     */
    public function __construct(
        private RequestStack $requestStack,
        private array $tueRanges,
    ) {
    }

    public function isOnCampus(): bool
    {
        $request = $this->requestStack->getCurrentRequest();
        if (null === $request) {
            return false;
        }

        return $this->matches($request->getClientIp());
    }

    public function matches(?string $clientIp): bool
    {
        if (
            null === $clientIp
            || [] === $this->tueRanges
        ) {
            return false;
        }

        // The reverse proxy is on TU/e space, inside the ranges below, so using its address would put every visitor on
        // campus as soon as a request arrives without a forwarded one.
        if (
            IpUtils::checkIp(
                $clientIp,
                Request::getTrustedProxies(),
            )
        ) {
            return false;
        }

        return IpUtils::checkIp(
            $clientIp,
            $this->tueRanges,
        );
    }
}
