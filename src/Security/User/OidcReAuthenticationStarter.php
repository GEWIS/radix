<?php

declare(strict_types=1);

namespace App\Security\User;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Http\Authenticator\OidcLoginAuthenticator;

/**
 * Starts the forced OIDC authorization request for sudo step-up. The wrapper keeps controllers and the entry point
 * independent of the authenticator service id.
 */
final readonly class OidcReAuthenticationStarter
{
    public function __construct(
        #[Autowire(service: 'security.authenticator.oidc_login.main')]
        private OidcLoginAuthenticator $authenticator,
    ) {
    }

    public function start(
        Request $request,
        TokenInterface $token,
    ): Response {
        return $this->authenticator->startReAuthentication(
            $request,
            $token,
        );
    }
}
