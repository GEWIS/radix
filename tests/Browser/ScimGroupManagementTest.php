<?php

declare(strict_types=1);

namespace App\Tests\Browser;

use App\Tests\Browser\Support\SignsInThroughTheBrowser;
use Facebook\WebDriver\WebDriverBy;
use Symfony\Component\Panther\Client;

use function bin2hex;
use function is_int;
use function preg_match;
use function random_bytes;
use function sprintf;
use function strtoupper;

/**
 * The SCIM group administration pages this branch adds, and the workflows on them that live in
 * the browser: creating a body's custom group from the modal its page opens, adding a member
 * through the member-lookup picker that fills the hidden membership number from its own fetch,
 * and deleting the group through the confirmation modal that carries the posting form. The page
 * of bodies allowed to have association-wide groups flips its Allow/Revoke button and back again.
 * A kernel test sees the templates; none of this.
 *
 * Writes are permanent — the server has a connection of its own — and display names are unique,
 * so every run names its groups after the moment it runs. The permission toggle is flipped back,
 * which leaves the seeded state as the seed had it.
 */
final class ScimGroupManagementTest extends BrowserTestCase
{
    use SignsInThroughTheBrowser;

    /**
     * The seeded member the directory search finds by name. The picker's first match is whoever
     * the search returns, so the test reads the name and number off the match rather than
     * pinning one; the query only has to reach an active member the add accepts.
     */
    private const string PICKER_QUERY = 'Teststudent';

    public function testTheCreateModalCreatesACustomGroup(): void
    {
        $client = static::createPantherClient();
        $this->signIn($client);

        $bodyId = $this->openABodyWithTheCreateForm($client);

        [
            $groupId, $unique
        ] = $this->createCustomGroup(
            $client,
            $bodyId,
        );

        self::assertGreaterThan(
            0,
            $groupId,
        );

        // The body's page lists the group the run just created.
        self::assertCount(
            1,
            $client->getCrawler()->filterXPath(sprintf(
                "//tr[contains(., '%s')]",
                $unique,
            )),
        );
    }

    public function testAMemberIsAddedThroughThePicker(): void
    {
        $client = static::createPantherClient();
        $this->signIn($client);

        $bodyId = $this->openABodyWithTheCreateForm($client);
        [$groupId] = $this->createCustomGroup(
            $client,
            $bodyId,
        );

        $client->request(
            'GET',
            sprintf(
                '/en/admin/scim-sync/groups/%d/edit',
                $groupId,
            ),
        );

        // The picker is the Stimulus controller: typing feeds its debounced search, and picking
        // the match fills the hidden membership number the form reads back. A raw post of that
        // number would prove nothing about the picker.
        $driver = $client->getWebDriver();
        $driver->findElement(
            WebDriverBy::cssSelector('input[data-member-lookup-target="input"]'),
        )->sendKeys(self::PICKER_QUERY);

        // The picker's controller is loaded on demand, and the input events that arrive before
        // its module has loaded are lost; the field is given the search's event again until the
        // dropdown answers, as a person typing again after nothing appeared would.
        $client->wait(30)->until(
            static function () use ($client): bool {
                $children = $client->executeScript(<<<'JS'
                    return (function () {
                        const wrap = document.querySelector('[data-controller="member-lookup"]');
                        wrap.querySelector('input[data-member-lookup-target="input"]')
                            .dispatchEvent(new Event('input', {bubbles: true}));

                        return wrap.querySelector('[data-member-lookup-target="results"]').children.length;
                    })();
                JS);

                return is_int($children) && 0 < $children;
            },
        );

        $option = $driver->findElement(
            WebDriverBy::cssSelector('[data-member-lookup-target="results"] .dropdown-item'),
        );
        $label = $option->getText();
        self::assertMatchesRegularExpression(
            '/^.+ \(\d+\)$/',
            $label,
        );
        self::assertSame(
            1,
            preg_match(
                '/^(.+) \((\d+)\)$/',
                $label,
                $matches,
            ),
        );
        $fullName = $matches[1];
        $lidnr = $matches[2];

        $option->click();

        self::assertSame(
            $lidnr,
            $driver->findElement(
                WebDriverBy::cssSelector('[data-member-lookup-target="lidnr"]'),
            )->getAttribute('value'),
        );

        $client->submitForm('Add member');
        $client->waitFor('.toast');

        $this->assertPageContains(
            $client,
            sprintf(
                '%s has been added to the group.',
                $fullName,
            ),
        );

        self::assertCount(
            1,
            $client->getCrawler()->filterXPath(sprintf(
                "//td[text()='%s']/following-sibling::td/code[text()='%s']",
                $fullName,
                $lidnr,
            )),
        );
    }

    public function testTheDeleteModalDeletesTheGroup(): void
    {
        $client = static::createPantherClient();
        $this->signIn($client);

        $bodyId = $this->openABodyWithTheCreateForm($client);
        [
            $groupId, $unique
        ] = $this->createCustomGroup(
            $client,
            $bodyId,
        );

        $client->request(
            'GET',
            sprintf(
                '/en/admin/scim-sync/groups/%d/edit',
                $groupId,
            ),
        );

        $client->waitFor(sprintf('[data-bs-target="#scim-group-delete-%d"]', $groupId));
        $client->executeScript(sprintf(
            'document.querySelector(\'[data-bs-target="#scim-group-delete-%d"]\').click();',
            $groupId,
        ));
        $client->waitForVisibility(sprintf('#scim-group-delete-%d', $groupId));

        $this->assertPageContains(
            $client,
            'Delete this group?',
        );
        self::assertSame(
            sprintf(
                '/en/admin/scim-sync/groups/%d/delete',
                $groupId,
            ),
            $client->getCrawler()->filter(sprintf('#scim-group-delete-%d form', $groupId))->attr('action'),
        );
        self::assertNotEmpty(
            $client->getCrawler()
                ->filter(sprintf('#scim-group-delete-%d input[name="_csrf_token"]', $groupId))
                ->attr('value'),
        );

        $client->getCrawler()->filter(sprintf('#scim-group-delete-%d button[type="submit"]', $groupId))->click();
        $client->waitFor('.toast');

        $this->assertPageContains(
            $client,
            'The group has been deleted; the SCIM source keeps its object, and the reconciliation reports it.',
        );
        self::assertStringContainsString(
            sprintf(
                '/en/admin/scim-sync/bodies/%d/groups',
                $bodyId,
            ),
            $client->getCurrentURL(),
        );

        // The body's page no longer lists the group.
        self::assertCount(
            0,
            $client->getCrawler()->filterXPath(sprintf(
                "//tr[contains(., '%s')]",
                $unique,
            )),
        );
    }

    public function testThePermissionToggleFlipsAndIsRestored(): void
    {
        $client = static::createPantherClient();
        $this->signIn($client);

        $client->request(
            'GET',
            '/en/admin/groups/permissions',
        );
        $client->waitFor('tbody tr');

        $before = $this->firstBodyToggleLabel($client);
        self::assertContains(
            $before,
            [
                'Allow',
                'Revoke',
            ],
        );

        $firstFlash = 'Allow' === $before
            ? 'The body may manage association-wide groups.'
            : 'The body may no longer manage association-wide groups.';

        $this->toggleFirstBody($client);
        // Both toggles land on this same address, and the page before the toggle still carries
        // its flash for a few seconds, so waiting for the new message rather than for any toast
        // is what tells the two pages apart.
        $client->waitForElementToContain(
            '#flash-toast-container',
            $firstFlash,
        );

        $this->assertPageContains(
            $client,
            $firstFlash,
        );

        $after = $this->firstBodyToggleLabel($client);
        self::assertSame(
            'Allow' === $before ? 'Revoke' : 'Allow',
            $after,
        );

        $secondFlash = 'Allow' === $after
            ? 'The body may manage association-wide groups.'
            : 'The body may no longer manage association-wide groups.';

        // Toggling back leaves the seed's state as the seed had it.
        $this->toggleFirstBody($client);
        $client->waitForElementToContain(
            '#flash-toast-container',
            $secondFlash,
        );

        $this->assertPageContains(
            $client,
            $secondFlash,
        );
        self::assertSame(
            $before,
            $this->firstBodyToggleLabel($client),
        );
    }

    /**
     * The first body whose page offers the create form: an abrogated body takes no new custom
     * groups, so its page carries no modal to open.
     */
    private function openABodyWithTheCreateForm(
        Client $client,
    ): int {
        $client->request(
            'GET',
            '/en/admin/scim-sync/bodies',
        );

        foreach ($client->getCrawler()->filter('a[href*="/admin/scim-sync/bodies/"]') as $link) {
            // Iterating a Panther crawler yields the raw WebDriver elements behind the nodes.
            $href = $link->getAttribute('href');
            if (
                null === $href
                || 1 !== preg_match(
                    '#/bodies/(\d+)/groups#',
                    $href,
                    $matches,
                )
            ) {
                continue;
            }

            $client->request(
                'GET',
                $href,
            );
            if (
                0 < $client->getCrawler()->filter('[data-bs-target="#create-body-group-modal"]')->count()
            ) {
                return (int) $matches[1];
            }
        }

        self::fail('No body offers the create form.');
    }

    /**
     * Creates a custom group through the body page's create modal and returns its id together
     * with the unique fragment the composed display name carries.
     *
     * @return array{int, string}
     */
    private function createCustomGroup(
        Client $client,
        int $bodyId,
    ): array {
        $client->request(
            'GET',
            sprintf(
                '/en/admin/scim-sync/bodies/%d/groups',
                $bodyId,
            ),
        );
        $client->waitFor('[data-bs-target="#create-body-group-modal"]');

        $client->executeScript(<<<'JS'
            document.querySelector('[data-bs-target="#create-body-group-modal"]').click();
        JS);
        $client->waitForVisibility('#create-body-group-modal');

        self::assertCount(
            1,
            $client->getCrawler()->filter(
                '#create-body-group-modal input[name="scim_custom_group[displayName]"]',
            ),
        );

        // Display names are unique, so every run names its group with a random suffix; the
        // page composes the body prefix onto it.
        $unique = strtoupper(bin2hex(random_bytes(4)));
        $client->submitForm(
            'Create group',
            [
                'scim_custom_group[displayName]' => 'proof' . $unique,
            ],
        );
        $client->waitFor('.toast');

        $this->assertPageContains(
            $client,
            'The group has been created.',
        );

        $editHref = $client->getCrawler()->filterXPath(sprintf(
            "//tr[contains(., '%s')]//a[contains(@href, '/edit')]",
            $unique,
        ))->attr('href');
        self::assertNotNull($editHref);
        self::assertMatchesRegularExpression(
            '#/groups/(\d+)/edit#',
            $editHref,
        );
        self::assertSame(
            1,
            preg_match(
                '#/groups/(\d+)/edit#',
                $editHref,
                $matches,
            ),
        );

        return [
            (int) $matches[1],
            $unique,
        ];
    }

    private function firstBodyToggleLabel(
        Client $client,
    ): string {
        return $client->getCrawler()
            ->filter('tbody tr')
            ->first()
            ->filter('button')
            ->text();
    }

    private function toggleFirstBody(
        Client $client,
    ): void {
        $client->getCrawler()
            ->filter('tbody tr')
            ->first()
            ->filter('button')
            ->click();
    }

    private function assertPageContains(
        Client $client,
        string $text,
    ): void {
        self::assertStringContainsString(
            $text,
            $client->getPageSource(),
        );
    }
}
