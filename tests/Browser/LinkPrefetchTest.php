<?php

declare(strict_types=1);

namespace App\Tests\Browser;

use App\Tests\Browser\Support\SignsInThroughTheBrowser;
use Symfony\Component\Panther\Client;

use function intval;
use function strval;

/**
 * Turbo fetches a link while the pointer is over it, and renders that response when the link is clicked. Such a
 * fetch is not the page to return to after signing in, and a link whose GET has a side effect is marked so that
 * it is not prefetched.
 */
final class LinkPrefetchTest extends BrowserTestCase
{
    use SignsInThroughTheBrowser;

    private const string PROTECTED = '/en/admin/pages';

    public function testCrossingAProtectedLinkDoesNotChangeWhereSigningInLeads(): void
    {
        $client = static::createPantherClient();
        $this->signOut($client);
        $this->crossProtectedLink($client);

        $client->executeScript('Turbo.visit("/en/user/login");');
        $client->waitFor('input[name="_username"]');
        $this->submitCredentials($client);

        self::assertSame(
            '/en/',
            $this->path($client),
        );
    }

    public function testClickingAProtectedLinkAfterCrossingItStillLeadsBackToIt(): void
    {
        $client = static::createPantherClient();
        $this->signOut($client);
        $this->crossProtectedLink($client);

        $client->getMouse()->clickTo('#probe');
        $client->waitFor('input[name="_username"]');
        $this->submitCredentials($client);

        self::assertSame(
            self::PROTECTED,
            $this->path($client),
        );
    }

    /**
     * Turbo dispatches `turbo:before-prefetch` on a link it is about to prefetch, at the moment the pointer enters it,
     * so the event is the decision itself and no delay has to be waited out. A link that is not prefetched never
     * dispatches it.
     */
    public function testCrossingTheLogoutLinkDoesNotSignOut(): void
    {
        $client = static::createPantherClient();
        $this->signIn($client);

        // Started from a page that is neither outcome, so the path read afterwards is where the visit ended.
        $client->request(
            'GET',
            '/en/',
        );
        $client->executeScript('document.getElementById("gws-member").click();');
        $client->waitFor('a[href*="logout"]');
        $client->executeScript(<<<'JS'
            window.__prefetchable = false;
            window.__entered = false;
            document.addEventListener(
                'turbo:before-prefetch',
                () => { window.__prefetchable = true; },
                { capture: true },
            );
            document.querySelector('a[href*="logout"]')
                .addEventListener('mouseenter', () => { window.__entered = true; }, { once: true });
        JS);
        $client->getMouse()->mouseMoveTo('a[href*="logout"]');
        // Turbo reads the link in a capture listener on the document, so its decision is made once the link's own
        // listener has run.
        $client->wait()->until(
            static fn (): bool => (bool) $client->executeScript('return window.__entered;'),
        );

        self::assertFalse(
            (bool) $client->executeScript('return window.__prefetchable;'),
            'The logout link is prefetched, so crossing it signs the user out.',
        );

        $client->executeScript('Turbo.visit("/en/user/security");');
        $client->wait()->until(
            fn (): bool => '/en/' !== $this->path($client),
        );

        self::assertSame(
            '/en/user/security',
            $this->path($client),
        );
    }

    private function signOut(Client $client): void
    {
        $client->request(
            'GET',
            '/en/user/logout',
        );
    }

    private function crossProtectedLink(Client $client): void
    {
        $client->request(
            'GET',
            '/en',
        );
        $client->executeScript(<<<'JS'
            window.__prefetched = 0;
            document.addEventListener('turbo:before-fetch-response', (event) => {
                if (event.target && event.target.id === 'probe') {
                    window.__prefetched++;
                }
            });
            document.body.insertAdjacentHTML(
                'beforeend',
                '<a id="probe" href="/en/admin/pages" '
                    + 'style="position:fixed;top:0;left:0;z-index:9999;padding:1rem">probe</a>'
            );
        JS);
        $client->getMouse()->mouseMoveTo('#probe');
        $client->wait()->until(
            static fn (): bool => 0 < intval($client->executeScript('return window.__prefetched;')),
        );
    }

    private function submitCredentials(Client $client): void
    {
        $client->submitForm(
            'Sign in',
            [
                '_username' => self::seededCredential('DEMO_CREDENTIALS_USERNAME'),
                '_password' => self::seededCredential('DEMO_CREDENTIALS_PASSWORD'),
            ],
        );
        $client->waitFor('[href*="logout"]');
    }

    private function path(Client $client): string
    {
        return strval($client->executeScript('return window.location.pathname;'));
    }
}
