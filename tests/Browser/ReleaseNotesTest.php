<?php

declare(strict_types=1);

namespace App\Tests\Browser;

use App\Tests\Browser\Support\SignsInThroughTheBrowser;

use function json_decode;

use const JSON_THROW_ON_ERROR;

final class ReleaseNotesTest extends BrowserTestCase
{
    use SignsInThroughTheBrowser;

    public function testTheOverviewShowsAndMarksSeenWhenClosed(): void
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

            const modal = document.createElement('div');
            modal.id = 'release-notes-test-modal';
            modal.className = 'modal fade';
            modal.innerHTML = `
                <div class="modal-dialog">
                    <div class="modal-content">
                        <div class="modal-header">
                            <h5 class="modal-title">Release notes</h5>
                            <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                        </div>
                        <div class="modal-body">A highlighted change.</div>
                    </div>
                </div>`;
            modal.dataset.controller = 'release-notes';
            modal.dataset.releaseNotesMarkUrlValue =
                document.querySelector('meta[name="gewis-release-notes-url"]').content;
            modal.dataset.releaseNotesCsrfValue =
                document.querySelector('meta[name="gewis-release-notes-csrf"]').content;
            modal.addEventListener('shown.bs.modal', () => {
                modal.dataset.shown = '1';
            });
            document.body.appendChild(modal);
            JS);

        $client->waitFor('#release-notes-test-modal.show[data-shown="1"]');
        $client->executeScript('document.querySelector("#release-notes-test-modal .btn-close").click();');
        $client->waitForInvisibility('#release-notes-test-modal.show');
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
