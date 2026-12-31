<?php

declare(strict_types=1);

namespace App\Tests\Browser;

use App\DataFixtures\User\UserReleaseSeenFixture;
use App\Tests\Browser\Support\SignsInThroughTheBrowser;

use function json_decode;

use const JSON_THROW_ON_ERROR;

final class ReleaseNotesTest extends BrowserTestCase
{
    use SignsInThroughTheBrowser;

    public function testTheOverviewShowsAndMarksSeenWhenClosed(): void
    {
        $client = static::createPantherClient();
        $this->signIn(
            $client,
            (string) UserReleaseSeenFixture::UNSEEN_MEMBER,
        );
        $client->request(
            'GET',
            '/en/',
        );
        $client->waitFor('#release-notes-modal');

        $client->wait()->until(
            static fn (): bool => true === $client->executeScript(<<<'JS'
                const modal = document.getElementById('release-notes-modal');

                if (modal === null || !modal.classList.contains('show')) {
                    return false;
                }

                const dialog = modal.querySelector('.modal-dialog');

                return dialog !== null && 'none' === getComputedStyle(dialog).transform;
                JS),
        );

        $client->executeScript(<<<'JS'
            window.__releaseNotesCalls = [];
            window.__releaseNotesStatus = null;
            const originalFetch = window.fetch.bind(window);
            window.fetch = (input, init) => {
                window.__releaseNotesCalls.push(String(input));
                return originalFetch(input, init).then((response) => {
                    window.__releaseNotesStatus = response.status;
                    return response;
                });
            };
            JS);

        $client->executeScript('document.querySelector("#release-notes-modal .btn-close").click();');
        $client->waitForInvisibility('#release-notes-modal.show');
        $client->wait()->until(
            static fn (): bool => 204 === (int) $client->executeScript('return window.__releaseNotesStatus;'),
        );

        $calls = json_decode(
            (string) $client->executeScript('return JSON.stringify(window.__releaseNotesCalls || []);'),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
        self::assertIsArray($calls);
        self::assertContains(
            '/en/whats-new/seen',
            $calls,
        );
    }

    public function testAutoMarkingPostsSeenOnConnect(): void
    {
        $client = static::createPantherClient();
        $this->signIn($client);
        $client->request(
            'GET',
            '/en/',
        );
        $client->waitFor('meta[name="gewis-release-notes-url"]');

        $client->executeScript(<<<'JS'
            window.__releaseNotesCalls = [];
            window.__releaseNotesStatus = null;
            const originalFetch = window.fetch.bind(window);
            window.fetch = (input, init) => {
                window.__releaseNotesCalls.push(String(input));
                return originalFetch(input, init).then((response) => {
                    window.__releaseNotesStatus = response.status;
                    return response;
                });
            };

            const marker = document.createElement('div');
            marker.dataset.controller = 'release-notes';
            marker.dataset.releaseNotesMarkUrlValue =
                document.querySelector('meta[name="gewis-release-notes-url"]').content;
            marker.dataset.releaseNotesCsrfValue =
                document.querySelector('meta[name="gewis-release-notes-csrf"]').content;
            marker.dataset.releaseNotesAutoMarkValue = 'true';
            document.body.appendChild(marker);
            JS);

        $client->wait()->until(
            static fn (): bool => 204 === (int) $client->executeScript('return window.__releaseNotesStatus;'),
        );

        $calls = json_decode(
            (string) $client->executeScript('return JSON.stringify(window.__releaseNotesCalls || []);'),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
        self::assertIsArray($calls);
        self::assertContains(
            '/en/whats-new/seen',
            $calls,
        );
    }

    public function testTheArchiveLoadsMoreReleasesAndRevealsClampedContent(): void
    {
        $client = static::createPantherClient();
        $this->signIn($client);
        $client->request(
            'GET',
            '/en/whats-new',
        );
        $client->waitFor('article.panel');

        self::assertSame(
            5,
            (int) $client->executeScript('return document.querySelectorAll("article.panel").length;'),
        );

        $client->wait()->until(
            static fn (): bool => true === $client->executeScript(
                'return [...document.querySelectorAll("[data-description-toggle-target=button]")]'
                . '.some((button) => !button.classList.contains("d-none"));',
            ),
        );
        $client->executeScript(<<<'JS'
            const button = [...document.querySelectorAll('[data-description-toggle-target="button"]')]
                .find((candidate) => !candidate.classList.contains('d-none'));
            button.click();
            JS);
        $client->wait()->until(
            static fn (): bool => true === $client->executeScript(
                'return document.querySelector(".clamped-text__content.expanded") !== null;',
            ),
        );

        $client->waitFor('[data-infinite-scroll-target="button"]');
        $client->executeScript(
            'document.querySelector(\'[data-infinite-scroll-target="button"]\').click();',
        );
        $client->wait()->until(
            static fn (): bool => 10 <= (int) $client->executeScript(
                'return [...document.querySelectorAll("article.panel")].length;',
            ),
        );

        self::assertStringContainsString(
            'v5.9.0',
            $client->getPageSource(),
        );
    }
}
