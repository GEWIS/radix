<?php

declare(strict_types=1);

namespace App\Tests\Browser;

use App\Tests\Browser\Support\SignsInThroughTheBrowser;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Panther\Client;

use function intval;
use function sprintf;
use function strval;

/**
 * Navigating from a virtual album (member photos, weekly photos) to the original album, and back, and closing the
 * viewer without losing the album's scroll position.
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

    /**
     * @return array<string, array{string, string}>
     */
    public static function viewerCloseTriggers(): array
    {
        return [
            'the close button' => [
                'close',
                'the close button',
            ],
            'browser Back' => [
                'back',
                'browser Back',
            ],
        ];
    }

    #[DataProvider('viewerCloseTriggers')]
    public function testClosingTheViewerKeepsTheScrollPosition(
        string $trigger,
        string $label,
    ): void {
        $client = static::createPantherClient();
        $this->signIn($client);

        // Narrow enough to keep the photos in two columns, short enough that the page scrolls.
        $this->resize(
            $client,
            480,
            800,
        );

        // Gala 2024 - Dinner, seeded with twenty-four photos.
        $client->request(
            'GET',
            '/en/photos/album/2',
        );
        $client->waitFor('[data-gallery-target="grid"] a[data-id]');

        // Both paths are a history back to the album entry, and Turbo handles that popstate only when the entry
        // carries its state.
        $client->wait()->until(static fn (): bool => (bool) $client->executeScript(
            'return Boolean(history.state && history.state.turbo);',
        ));

        $clickVisibleTile = <<<'JS'
            const tile = [...document.querySelectorAll('[data-gallery-target="grid"] a[data-id]')]
                .find((candidate) => {
                    const rect = candidate.getBoundingClientRect();

                    return rect.top < window.innerHeight && rect.bottom > 0;
                });
            if (tile) {
                tile.click();

                return true;
            }

            return false;
            JS;

        // The masonry mounts tiles around the viewport, so scroll first and wait for one to become clickable.
        $client->executeScript('window.scrollTo(0, document.documentElement.scrollHeight);');
        $client->wait()->until(static fn (): bool => (bool) $client->executeScript($clickVisibleTile));
        $client->waitFor('.pswp');

        $scrollY = intval($client->executeScript('return window.scrollY;'));
        self::assertGreaterThan(
            0,
            $scrollY,
        );

        $client->executeScript(<<<'JS'
            window.__viewerVisited = false;
            document.addEventListener('turbo:visit', () => { window.__viewerVisited = true; }, { once: true });
            JS);
        if ('back' === $trigger) {
            $client->navigate()->back();
        } else {
            $client->executeScript('document.querySelector(".pswp__button--close").click();');
        }

        $client->waitForInvisibility('.pswp');

        // Closing pops the viewer's history entry. Turbo handles that popstate in the same task the hash is stripped
        // in, so once the hash is gone a restore visit would already have announced itself, and it is the visit that
        // re-renders the album and loses the scroll position.
        $client->wait()->until(static fn (): bool => (bool) $client->executeScript(
            'return "" === window.location.hash;',
        ));

        self::assertFalse(
            (bool) $client->executeScript('return window.__viewerVisited;'),
            sprintf(
                'Closing the viewer with %s re-rendered the album.',
                $label,
            ),
        );
        self::assertSame(
            $scrollY,
            intval($client->executeScript('return window.scrollY;')),
        );
        self::assertSame(
            '',
            strval($client->executeScript('return window.location.hash;')),
        );
    }

    public function testClosingAfterDeepLinkLandsOnTheLastViewedPhoto(): void
    {
        $client = static::createPantherClient();
        $this->signIn($client);

        // Small enough that the seeded album spans several rows.
        $this->resize(
            $client,
            480,
            800,
        );

        // Read the first photo of the scrollable album.
        $client->request(
            'GET',
            '/en/photos/album/2',
        );
        $client->waitFor('[data-gallery-target="grid"] a[data-id]');
        $pid = strval($client->executeScript(
            'return document.querySelector(\'[data-gallery-target="grid"] a[data-id]\').dataset.id;',
        ));

        // Leave the album first, so the deep link is a full navigation rather than a same-page hash change.
        $client->request(
            'GET',
            '/en/photos',
        );
        $client->waitFor('body');
        $client->request(
            'GET',
            '/en/photos/album/2#pid=' . $pid,
        );
        $client->waitFor('.pswp--open');
        $scrollBefore = intval($client->executeScript('return window.scrollY;'));

        // Move several rows down, so closing has a different part of the album to land on.
        $client->wait()->until(static fn (): bool => (bool) $client->executeScript(
            'return null !== document.querySelector(".pswp__button--arrow--next");',
        ));
        $lastPid = $pid;
        for ($i = 0; $i < 5; ++$i) {
            $client->executeScript('document.querySelector(".pswp__button--arrow--next").click();');
            // The hash is written from the viewer's change event, which it fires when the transition has finished and
            // the current slide is the new one, so waiting for the hash is waiting for the viewer to settle.
            $client->wait()->until(static fn (): bool => (bool) $client->executeScript(
                'return window.location.hash !== "#pid=' . $lastPid . '";',
            ));
            $lastPid = strval($client->executeScript('return window.location.hash.replace("#pid=", "");'));
        }

        $client->executeScript('document.querySelector(".pswp__button--close").click();');
        $client->waitForInvisibility('.pswp');
        $client->wait()->until(static fn (): bool => (bool) $client->executeScript(
            'return "" === window.location.hash;',
        ));

        self::assertSame(
            '/en/photos/album/2',
            $this->path($client),
        );
        self::assertSame(
            '',
            strval($client->executeScript('return window.location.hash;')),
        );
        self::assertSelectorNotExists('.pswp');
        self::assertGreaterThan(
            $scrollBefore,
            intval($client->executeScript('return window.scrollY;')),
            'Closing after browsing must move the grid to the last-viewed photo.',
        );

        $tile = sprintf(
            '[data-gallery-target="grid"] a[data-id="%s"]',
            $lastPid,
        );
        $client->waitFor($tile);
        self::assertTrue(
            (bool) $client->executeScript(sprintf(
                'const rect = document.querySelector(\'%s\').getBoundingClientRect();'
                . ' return Math.abs((rect.top + rect.bottom) / 2 - window.innerHeight / 2) < 4;',
                $tile,
            )),
            'The last-viewed photo must be centred after closing.',
        );
    }

    private function path(Client $client): string
    {
        return strval($client->executeScript('return window.location.pathname;'));
    }
}
