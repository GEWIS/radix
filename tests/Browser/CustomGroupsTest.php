<?php

declare(strict_types=1);

namespace App\Tests\Browser;

use App\Tests\Browser\Support\SignsInThroughTheBrowser;
use Symfony\Component\Panther\Client;

/**
 * The administration's custom groups page under System > Groups: the create control in the table
 * heading and the modal it opens. The modal is opened by Bootstrap, so only a browser test sees
 * whether the button reaches it.
 */
final class CustomGroupsTest extends BrowserTestCase
{
    use SignsInThroughTheBrowser;

    public function testTheAddButtonOpensTheCreateModal(): void
    {
        $client = static::createPantherClient();
        $this->signIn($client);

        $client->request(
            'GET',
            '/en/admin/groups',
        );

        $client->waitFor('[data-bs-target="#create-group-modal"]');

        $client->executeScript(<<<'JS'
            document.querySelector('[data-bs-target="#create-group-modal"]').click();
        JS);
        $client->waitForVisibility('#create-group-modal');

        $this->assertPageContains(
            $client,
            'The group is linked to no body',
        );
        self::assertCount(
            1,
            $client->getCrawler()->filter(
                '#create-group-modal input[name="scim_custom_group[displayName]"]',
            ),
        );

        $client->executeScript(<<<'JS'
            document.querySelector('#create-group-modal [data-bs-dismiss="modal"]').click();
        JS);
        $client->waitForInvisibility('#create-group-modal');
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
