<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Http\EntryPoint\AuthenticationEntryPointInterface;

/**
 * Redirects an unauthenticated browser test to the login page without starting OIDC discovery against a provider the
 * test stack does not run.
 */
final readonly class TestAuthenticationEntryPoint implements AuthenticationEntryPointInterface
{
    public function start(
        Request $request,
        ?AuthenticationException $authException = null,
    ): Response {
        return new RedirectResponse('/en/user/login');
    }
}
