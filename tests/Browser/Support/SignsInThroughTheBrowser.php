<?php

declare(strict_types=1);

namespace App\Tests\Browser\Support;

use Symfony\Component\Panther\Client;

/**
 * Signs in through the test kernel's own route, because the browser talks to a server process and the production
 * sign-in flow needs an external identity provider. Member 8000 is an administrator in the fixtures, and signing in
 * grants sudo mode for as long as it lasts, so the administrative pages are reachable afterwards.
 */
trait SignsInThroughTheBrowser
{
    private function signIn(
        Client $client,
        ?string $login = null,
    ): void {
        // Signing in replaces the account in the existing session. Signing out first would redirect requests still in
        // flight from the previous page to the login page, whose response can replace the session cookie.
        $client->request(
            'GET',
            '/_test/login?lidnr=' . ($login ?? '8000'),
        );

        $client->waitFor('[href*="logout"]');
    }
}
