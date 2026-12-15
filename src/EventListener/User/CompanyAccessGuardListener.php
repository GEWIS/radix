<?php

declare(strict_types=1);

namespace App\EventListener\User;

use App\Entity\User\CompanyUser;
use App\Entity\User\Enums\SecurityEventType;
use App\Security\User\Firewall;
use App\Security\User\UserChecker;
use App\Service\User\CompanyUserAccessPolicy;
use App\Service\User\SecurityEventLogger;
use App\Service\User\SessionEnd;
use DateTimeImmutable;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Bundle\SecurityBundle\Security\FirewallMap;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\RequestEvent;

/**
 * Ends a portal session the moment the representative behind it may no longer be there: the board has shut them out,
 * or the company's contract has run out while they were signed in. Nothing marks either event on the session itself,
 * so it is checked per request rather than at the next sign-in.
 */
#[AsEventListener(event: RequestEvent::class)]
final readonly class CompanyAccessGuardListener
{
    public function __construct(
        private CompanyUserAccessPolicy $companyUserAccessPolicy,
        private Security $security,
        #[Autowire(service: 'security.firewall.map')]
        private FirewallMap $firewallMap,
        private SecurityEventLogger $securityEvents,
        private SessionEnd $sessionEnd,
    ) {
    }

    public function __invoke(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();
        if (Firewall::Company->value !== $this->firewallMap->getFirewallConfig($request)?->getName()) {
            return;
        }

        $companyUser = $this->security->getUser();
        if (!$companyUser instanceof CompanyUser) {
            return;
        }

        if (
            $this->companyUserAccessPolicy->isAllowed(
                $companyUser,
                new DateTimeImmutable('now'),
            )
        ) {
            return;
        }

        $this->securityEvents->record(
            SecurityEventType::CompanyAccessRevoked,
            $companyUser->getUserIdentifier(),
            Firewall::Company->value,
            [],
            $request,
        );

        $this->sessionEnd->end(
            $event,
            Firewall::Company->loginRoute(),
            UserChecker::BLANKET_DENIAL,
        );
    }
}
