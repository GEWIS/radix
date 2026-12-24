<?php

declare(strict_types=1);

namespace App\Tests\Browser;

use App\Tests\Browser\Support\SignsInThroughTheBrowser;
use Symfony\Component\Panther\Client;

use function json_encode;

use const JSON_THROW_ON_ERROR;

/**
 * Special-theme unlocks and theme choices must not cross between the signed-out browser state and the account.
 *
 * The account is authoritative while signed in: its theme and unlocks come from the server-rendered head meta tags,
 * and unlocking or choosing a theme there does not write local storage. Turbo replaces the head meta tags on login and
 * logout, so the theme is re-read instead of leaving the previous page's state in charge.
 */
final class ThemeStateTest extends BrowserTestCase
{
    use SignsInThroughTheBrowser;

    private const string OTHER_MEMBER = '8002';

    public function testALocalUnlockDoesNotCarryIntoASignedInAccount(): void
    {
        $client = static::createPantherClient();
        $this->signOut($client);
        $client->executeScript('window.localStorage.clear();');
        $client->request(
            'GET',
            '/en/',
        );
        $client->waitFor('nav.navbar-gewis');
        $client->waitFor('[data-bs-theme-value][aria-pressed="true"]');

        $this->typeKeys(
            $client,
            [
                'ArrowUp',
                'ArrowUp',
                'ArrowDown',
                'ArrowDown',
                'ArrowLeft',
                'ArrowRight',
                'ArrowLeft',
                'ArrowRight',
                'b',
                'a',
            ],
        );
        $client->waitFor('[data-theme-unlocked-section]:not([hidden])');
        self::assertSame(
            '1',
            $client->executeScript('return window.localStorage.getItem("theme-unlocked-gewis-terminal");'),
        );
        self::assertSame(
            'gewis-terminal',
            $client->executeScript('return document.documentElement.getAttribute("data-bs-theme");'),
        );

        $this->signIn(
            $client,
            self::OTHER_MEMBER,
        );
        $client->wait()->until(
            static fn (): bool => 'gewis-terminal' !== $client->executeScript(
                'return document.documentElement.getAttribute("data-bs-theme");',
            ),
        );

        self::assertTrue(
            (bool) $client->executeScript(
                'return document.querySelector(\'[data-theme-unlocked="gewis-terminal"]\').hidden;',
            ),
            'The account has not unlocked the terminal theme, so the local unlock must not reveal it.',
        );
        self::assertTrue(
            (bool) $client->executeScript('return null !== document.querySelector(\'meta[name="gewis-theme-url"]\');'),
        );

        $this->signOut($client);
        $client->executeScript('window.localStorage.clear();');
    }

    public function testASignedInUnlockIsNotWrittenToLocalStorageAndIsDroppedOnLogout(): void
    {
        $client = static::createPantherClient();
        $this->signOut($client);
        $client->executeScript('window.localStorage.clear();');
        $this->signIn(
            $client,
            self::OTHER_MEMBER,
        );
        $client->waitFor('[data-bs-theme-value][aria-pressed="true"]');

        $this->typeKeys(
            $client,
            [
                '1',
                '3',
                '3',
                '7',
            ],
        );
        $client->waitFor('[data-theme-unlocked-section]:not([hidden])');
        $client->wait()->until(
            static fn (): bool => 'gewis-cyberpunk' === $client->executeScript(
                'return document.documentElement.getAttribute("data-bs-theme");',
            ),
        );
        self::assertSame(
            0,
            $client->executeScript(<<<'JS'
                return Object.keys(window.localStorage)
                    .filter((key) => key === 'theme' || key.startsWith('theme-unlocked-'))
                    .length;
                JS),
        );

        $client->executeScript('Turbo.visit("/en/user/logout");');
        $client->waitFor('a[href*="/user/login"]');
        $client->wait()->until(
            static fn (): bool => 'gewis-cyberpunk' !== $client->executeScript(
                'return document.documentElement.getAttribute("data-bs-theme");',
            ),
        );

        self::assertTrue(
            (bool) $client->executeScript(
                'return document.querySelector("[data-theme-unlocked-section]").hidden;',
            ),
            'A special theme unlocked by the account must not remain available after logging out.',
        );
        self::assertSame(
            0,
            $client->executeScript(<<<'JS'
                return Object.keys(window.localStorage)
                    .filter((key) => key === 'theme' || key.startsWith('theme-unlocked-'))
                    .length;
                JS),
        );
        $client->executeScript('window.localStorage.clear();');
    }

    private function signOut(Client $client): void
    {
        $client->request(
            'GET',
            '/en/user/logout',
        );
        $client->waitFor('a[href*="/user/login"]');
    }

    /**
     * @param list<string> $keys
     */
    private function typeKeys(
        Client $client,
        array $keys,
    ): void {
        $encoded = json_encode(
            $keys,
            JSON_THROW_ON_ERROR,
        );
        $client->executeScript(<<<JS
            document.activeElement?.blur();
            for (const key of {$encoded}) {
                window.dispatchEvent(new KeyboardEvent('keydown', { key, bubbles: true }));
            }
            JS);
    }
}
