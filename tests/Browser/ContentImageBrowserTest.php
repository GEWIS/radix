<?php

declare(strict_types=1);

namespace App\Tests\Browser;

use App\Tests\Browser\Support\SignsInThroughTheBrowser;
use Facebook\WebDriver\Exception\TimeoutException;
use Symfony\Component\Panther\Client;

/**
 * The image browser modal of the description editors, reached the way a writer reaches it: through the stepper, to
 * the step that has an editor, and from the editor's images button. The modal is rendered only on that step,
 * because its controller opens a Mercure connection as soon as it is in the page, and the listing inside it is a
 * live component of its own.
 *
 * The window is widened first: the two editors sit side by side, and at a narrow width the toolbar collapses its
 * later buttons (images included) into an overflow menu that is not in the DOM until it is opened.
 *
 * Nothing here uploads, so nothing is written: the run a creation step files uploads under is abandoned, and the
 * sweep throws it away.
 */
final class ContentImageBrowserTest extends BrowserTestCase
{
    use SignsInThroughTheBrowser;

    public function testTheCareerEditorOpensItsImageBrowserFromTheImagesButton(): void
    {
        $client = static::createPantherClient();
        $this->signIn($client);
        $this->resize(
            $client,
            2560,
            1440,
        );

        $client->request(
            'GET',
            '/en/admin/career/companies/create',
        );

        // The identity step comes before the profile step that has the description editors.
        $client->waitFor('input[name$="[slugName]"]');
        $client->executeScript(<<<'JS'
            document.querySelector('input[name$="[name]"]').value = 'Browser Image Test';
            document.querySelector('input[name$="[slugName]"]').value = 'browser-image-test';
JS,);

        $client->submitForm('Next');

        $client->waitFor('#career-content-images');
        $client->waitFor('.ck-toolbar');

        $this->openBrowser(
            $client,
            '#career-content-images',
        );

        self::assertSelectorTextContains(
            '#career-content-images',
            'Nothing has been uploaded for this company yet.',
        );
    }

    public function testThePageEditorOpensItsImageBrowserFromTheImagesButton(): void
    {
        $client = static::createPantherClient();
        $this->signIn($client);
        $this->resize(
            $client,
            2560,
            1440,
        );

        $client->request(
            'GET',
            '/en/admin/pages/create',
        );

        // The address step comes before the content step that has the editor. Every field on it is optional on
        // its own, but the address as a whole has to be one nothing else claims.
        $client->waitFor('input[name$="[categoryEN]"]');
        $client->executeScript(<<<'JS'
            document
                .querySelectorAll('input[name$="[categoryNL]"], input[name$="[categoryEN]"]')
                .forEach((field) => {
                    field.value = 'image-browser-test';
                });
JS,);

        $client->submitForm('Next');

        $client->waitFor('#page-images');
        $client->waitFor('.ck-toolbar');

        $this->openBrowser(
            $client,
            '#page-images',
        );

        self::assertSelectorTextContains(
            '#page-images',
            'Nothing has been uploaded for this page yet.',
        );
    }

    /**
     * Presses the editors' images button until the browser opens. The button's controller is fetched on demand, so
     * a press can land before the listener that opens the dialog is in place; on a busy machine that happens
     * often enough to matter, and the button is the only way in.
     */
    private function openBrowser(
        Client $client,
        string $modal,
    ): void {
        for ($attempt = 0;; ++$attempt) {
            $client->getCrawler()->selectButton('Images')->click();

            try {
                $client->waitFor(
                    $modal . '.show',
                    10,
                );

                return;
            } catch (TimeoutException) {
                if ($attempt >= 2) {
                    self::fail('The image browser did not open from the images button.');
                }
            }
        }
    }
}
