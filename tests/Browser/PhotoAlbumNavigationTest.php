<?php

declare(strict_types=1);

namespace App\Tests\Browser;

use App\Tests\Browser\Support\SignsInThroughTheBrowser;
use Symfony\Component\Panther\Client;

use function boolval;
use function intval;
use function strval;
use function usleep;

/**
 * Navigating from a virtual album (member photos, weekly photos) to the original album, and back.
 *
 * The PhotoSwipe viewer adds its own hash-based history entries. When the "Go to the original album" button is
 * clicked, the viewer must close before the navigation happens, or the history stack gets polluted and the back
 * button returns the wrong page.
 */
final class PhotoAlbumNavigationTest extends BrowserTestCase
{
    use SignsInThroughTheBrowser;

    public function testBackFromOriginalAlbumReturnsToMemberPhotos(): void
    {
        $client = static::createPantherClient();
        $this->signIn($client);

        // Member 8030 is tagged in several seeded photos.
        $client->request(
            'GET',
            '/en/photos/member/8030',
        );

        // Wait for the grid to load.
        $client->waitFor('[data-gallery-target="grid"] a');

        // Open the first photo in the viewer.
        $client->executeScript('document.querySelector(\'[data-view-label] a\').click();');

        // Wait for the PhotoSwipe viewer to open.
        $client->waitFor('.pswp');

        // Wait for the album button to become visible (the change event must fire first).
        $client->wait()->until(
            static fn (): bool => (bool) $client->executeScript(
                'const btn = document.querySelector(".pswp__button--album-button");'
                . ' return btn && !btn.hidden;',
            ),
        );

        // Click the "Go to the original album" button.
        $client->executeScript('document.querySelector(".pswp__button--album-button").click();');

        // Wait for the navigation to complete. The URL should now be the album page.
        $client->waitFor('body');
        $albumPath = $this->path($client);
        self::assertStringContainsString(
            '/photos/album/',
            $albumPath,
        );

        // Verify the viewer is closed (no PhotoSwipe overlay).
        self::assertSelectorNotExists('.pswp__container');

        // Go back in history.
        $client->navigate()->back();

        // Wait for the navigation to complete.
        $client->waitFor('body');
        $memberPath = $this->path($client);

        // Should be back on the member's photos page, not the album page.
        self::assertSame(
            '/en/photos/member/8030',
            $memberPath,
        );
        self::assertNotSame(
            $albumPath,
            $memberPath,
        );
    }

    public function testClosingViewerPreservesScrollPosition(): void
    {
        $client = static::createPantherClient();
        $this->signIn($client);

        $client->request(
            'GET',
            '/en/photos/member/8030',
        );
        $client->waitFor('[data-gallery-target="grid"] a');

        // Ensure the grid is tall enough to scroll regardless of seeded photo count or headless viewport height.
        $client->executeScript(
            'window.__galleryBody = document.body;'
            . ' document.querySelector(\'[data-gallery-target="grid"]\').style.minHeight = "3000px";'
            . ' window.scrollTo({ top: 600, behavior: "instant" });',
        );
        $scrollBefore = intval($client->executeScript('return Math.round(window.scrollY);'));
        self::assertGreaterThan(
            0,
            $scrollBefore,
        );

        // Open a photo and close it with the toolbar close button.
        $client->executeScript('document.querySelector(\'[data-gallery-target="grid"] a\').click();');
        $client->waitFor('.pswp--open');
        $client->executeScript('document.querySelector(".pswp__button--close").click();');
        $client->wait()->until(
            static fn (): bool => boolval($client->executeScript(
                'return null === document.querySelector(".pswp") && "" === window.location.hash;',
            )),
        );
        // Allow time for any unintended Turbo restore visit to replace the body or reset scroll.
        usleep(500_000);

        self::assertTrue(
            boolval($client->executeScript('return window.__galleryBody === document.body;')),
            'Closing the viewer must not trigger a Turbo restore visit.',
        );
        self::assertSame(
            $scrollBefore,
            intval($client->executeScript('return Math.round(window.scrollY);')),
        );

        // Open a photo again and close it with the browser back button.
        $client->executeScript('document.querySelector(\'[data-gallery-target="grid"] a\').click();');
        $client->waitFor('.pswp--open');
        $client->navigate()->back();
        $client->wait()->until(
            static fn (): bool => boolval($client->executeScript(
                'return null === document.querySelector(".pswp") && "" === window.location.hash;',
            )),
        );
        usleep(500_000);

        self::assertTrue(
            boolval($client->executeScript('return window.__galleryBody === document.body;')),
            'Closing the viewer with browser Back must not trigger a Turbo restore visit.',
        );
        self::assertSame(
            $scrollBefore,
            intval($client->executeScript('return Math.round(window.scrollY);')),
        );
    }

    public function testClosingAfterDeepLinkAndNextSlideDoesNotReopenViewer(): void
    {
        $client = static::createPantherClient();
        $this->signIn($client);

        // Load the member album once to read a valid photo id for the deep link, then leave the page so the deep-link
        // request below performs a full navigation rather than an in-page hash jump.
        $client->request(
            'GET',
            '/en/photos/member/8030',
        );
        $client->waitFor('[data-gallery-target="grid"] a');
        $firstPid = strval($client->executeScript(
            'return document.querySelector(\'[data-gallery-target="grid"] a\').dataset.id;',
        ));
        $client->request(
            'GET',
            '/en/photos',
        );
        $client->waitFor('body');

        // Arrive via a #pid deep link, move to the next slide, then close the viewer.
        $client->request(
            'GET',
            '/en/photos/member/8030#pid=' . $firstPid,
        );
        $client->waitFor('.pswp--open');
        $client->executeScript('document.querySelector(".pswp__button--arrow--next").click();');
        $client->wait()->until(
            static fn (): bool => boolval($client->executeScript(
                'return window.location.hash.startsWith("#pid=") && window.location.hash !== "#pid=' . $firstPid . '";',
            )),
        );
        $client->executeScript('document.querySelector(".pswp__button--close").click();');
        $client->wait()->until(
            static fn (): bool => boolval($client->executeScript(
                'return null === document.querySelector(".pswp") && "" === window.location.hash;',
            )),
        );
        usleep(500_000);

        self::assertSame(
            '/en/photos/member/8030',
            $this->path($client),
        );
        self::assertSame(
            '',
            strval($client->executeScript('return window.location.hash;')),
        );
        self::assertSelectorNotExists('.pswp');
    }

    private function path(Client $client): string
    {
        return strval($client->executeScript('return window.location.pathname;'));
    }
}
