<?php

declare(strict_types=1);

namespace App\Tests\Integration\Twig;

use App\Tests\Integration\DatabaseTestCase;
use App\ViewModel\Application\ReleaseNotes\Release;
use DateTimeImmutable;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Twig\Environment;

use function html_entity_decode;

final class ReleaseNotesModalTest extends DatabaseTestCase
{
    public function testModalRendersOnlyHighlightsAndTheMarkUrl(): void
    {
        $request = Request::create('/en/');
        $session = self::getContainer()->get('session.factory')->createSession();
        self::assertInstanceOf(
            FlashBagAwareSessionInterface::class,
            $session,
        );
        $request->setSession($session);
        self::getContainer()->get('request_stack')->push($request);

        $twig = self::getContainer()->get(Environment::class);
        self::assertInstanceOf(
            Environment::class,
            $twig,
        );

        $release = new Release(
            'v5.12.0',
            'https://example.test/v5.12.0',
            new DateTimeImmutable('2026-12-28'),
            "##### Added\n\n* A full change that is not a highlight.",
            "##### Added\n\n* A highlighted change for the overview.",
        );

        $html = html_entity_decode($twig->render(
            'partials/application/release-notes-modal.html.twig',
            ['unseenReleases' => [$release]],
        ));

        self::assertStringContainsString(
            'id="release-notes-modal"',
            $html,
        );
        self::assertStringContainsString(
            'data-controller="release-notes"',
            $html,
        );
        self::assertStringContainsString(
            'data-release-notes-mark-url-value="/en/whats-new/seen"',
            $html,
        );
        self::assertStringContainsString(
            '<h5>Added</h5>',
            $html,
        );
        self::assertStringContainsString(
            'A highlighted change for the overview.',
            $html,
        );
        self::assertStringNotContainsString(
            'A full change that is not a highlight.',
            $html,
        );
        self::assertStringContainsString(
            'href="/en/whats-new"',
            $html,
        );
    }

    public function testArchiveMarksUnseenReleasesOnLoad(): void
    {
        $request = Request::create('/en/whats-new');
        $session = self::getContainer()->get('session.factory')->createSession();
        self::assertInstanceOf(
            FlashBagAwareSessionInterface::class,
            $session,
        );
        $request->setSession($session);
        self::getContainer()->get('request_stack')->push($request);

        $twig = self::getContainer()->get(Environment::class);
        self::assertInstanceOf(
            Environment::class,
            $twig,
        );

        $html = html_entity_decode($twig->render(
            'user/release-notes/index.html.twig',
            [
                'hasUnseen' => true,
            ],
        ));

        self::assertStringContainsString(
            'data-controller="release-notes"',
            $html,
        );
        self::assertStringContainsString(
            'data-release-notes-auto-mark-value="true"',
            $html,
        );
        self::assertStringContainsString(
            'data-release-notes-mark-url-value="/en/whats-new/seen"',
            $html,
        );
    }
}
