<?php

declare(strict_types=1);

namespace App\Tests\Browser;

use App\Tests\Browser\Support\SignsInThroughTheBrowser;

/**
 * The saved-query result pagination is a live component, so its controls only work once the browser has connected
 * the component. Clicking page 2 must request the next page without navigating away from the page.
 */
final class QueryPaginationTest extends BrowserTestCase
{
    use SignsInThroughTheBrowser;

    public function testTheResultPaginationLoadsTheNextPageThroughTheLiveComponent(): void
    {
        $client = static::createPantherClient();
        $this->signIn($client);

        $client->request(
            'GET',
            '/en/admin/query',
        );
        $client->waitFor('[data-query-editor-target="editor"]');

        $client->submitForm(
            'Execute',
            [
                'query_save[query]' => 'SELECT m.lidnr FROM db:Member m',
            ],
        );

        $client->waitFor('[data-live-page-param="2"]');
        $client->executeScript(
            'document.querySelector(\'[data-live-page-param="2"]\').click();',
        );
        $client->waitForElementToContain(
            'nav[aria-label="Pagination"] p',
            'Page 2 of',
        );

        self::assertStringContainsString(
            '/en/admin/query',
            $client->getCurrentURL(),
        );
    }
}
