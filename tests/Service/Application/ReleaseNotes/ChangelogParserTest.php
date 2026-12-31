<?php

declare(strict_types=1);

namespace App\Tests\Service\Application\ReleaseNotes;

use App\Service\Application\ReleaseNotes\ChangelogParser;
use App\ViewModel\Application\ReleaseNotes\Release;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

use function array_map;
use function dirname;
use function file_get_contents;
use function file_put_contents;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;

final class ChangelogParserTest extends TestCase
{
    public function testParsesReleasedEntryWithHighlightsAndArchive(): void
    {
        $parser = $this->parser();
        $result = $parser->parseContent($this->changelog(<<<'MD'
### Unreleased

#### Added
* Not released yet. <!-- highlight -->

### [v5.12.0](https://example.test/v5.12.0) (2026-12-28)

#### Added
* Added activity templates. <!-- highlight -->
* Added another change.

#### Fixed
* Fixed a bug.

#### Internal
* Updated dependencies.
MD));

        self::assertSame(
            [],
            $result['errors'],
        );
        self::assertCount(
            1,
            $result['releases'],
        );

        $release = $result['releases'][0];
        self::assertSame(
            'v5.12.0',
            $release->version,
        );
        self::assertSame(
            'https://example.test/v5.12.0',
            $release->url,
        );
        self::assertSame(
            '2026-12-28',
            $release->publishedAt->format('Y-m-d'),
        );
        self::assertTrue($release->hasHighlights());
        self::assertStringContainsString(
            'Added activity templates.',
            $release->highlightsMarkdown,
        );
        self::assertStringNotContainsString(
            'Added another change.',
            $release->highlightsMarkdown,
        );
        self::assertStringNotContainsString(
            'Fixed a bug.',
            $release->highlightsMarkdown,
        );
        self::assertStringNotContainsString(
            'Updated dependencies.',
            $release->highlightsMarkdown,
        );
        self::assertStringNotContainsString(
            '<!-- highlight -->',
            $release->highlightsMarkdown,
        );
        self::assertStringContainsString(
            'Added another change.',
            $release->archiveMarkdown,
        );
        self::assertStringContainsString(
            'Fixed a bug.',
            $release->archiveMarkdown,
        );
        self::assertStringContainsString(
            'Updated dependencies.',
            $release->archiveMarkdown,
        );
        self::assertStringNotContainsString(
            '<!-- highlight -->',
            $release->archiveMarkdown,
        );
        self::assertStringContainsString(
            '##### Internal',
            $release->archiveMarkdown,
        );
    }

    public function testIgnoresOldFormatAndUnreleasedEntries(): void
    {
        $parser = $this->parser();
        $result = $parser->parseContent($this->changelog(<<<'MD'
### Unreleased

#### Added
* An unreleased entry. <!-- highlight -->

### [v5.11.2](https://example.test/v5.11.2) (2026-12-25
* An old flat entry.

### [v5.11.1](https://example.test/v5.11.1) (2026-12-25)
* Another old flat entry.
MD));

        self::assertSame(
            [],
            $result['errors'],
        );
        self::assertSame(
            [],
            $result['releases'],
        );
    }

    public function testParsesNoHighlightReleaseForTheArchive(): void
    {
        $parser = $this->parser();
        $result = $parser->parseContent($this->changelog(<<<'MD'
### [v5.12.0](https://example.test/v5.12.0) (2026-12-28)

#### Fixed
* Fixed a bug.

#### Internal
* Updated dependencies.
MD));

        self::assertSame(
            [],
            $result['errors'],
        );
        self::assertCount(
            1,
            $result['releases'],
        );
        self::assertFalse($result['releases'][0]->hasHighlights());
        self::assertSame(
            '',
            $result['releases'][0]->highlightsMarkdown,
        );
        self::assertStringContainsString(
            'Fixed a bug.',
            $result['releases'][0]->archiveMarkdown,
        );
    }

    public function testReportsUnknownDuplicateAndOutOfOrderSubsections(): void
    {
        $parser = $this->parser();
        $result = $parser->parseContent($this->changelog(<<<'MD'
### Unreleased

#### Added
* One.

#### Added
* Two.

#### Fixed
* Three.

#### Changed
* Four.

#### Other
* Five.
MD));

        $errors = $result['errors'];
        self::assertSame(
            [],
            $result['releases'],
        );
        self::assertStringContainsString(
            'duplicate subsection "Added"',
            $errors[0] ?? '',
        );
        self::assertStringContainsString(
            'out of order',
            $errors[1] ?? '',
        );
        self::assertStringContainsString(
            'unknown subsection "Other"',
            $errors[2] ?? '',
        );
    }

    public function testRejectsMarkersInInternalAndMarkersNotAtTheEnd(): void
    {
        $parser = $this->parser();
        $result = $parser->parseContent($this->changelog(<<<'MD'
### [v5.12.0](https://example.test/v5.12.0) (2026-12-28)

#### Added
* A marker in the middle <!-- highlight --> of the line.

#### Internal
* Internal work. <!-- highlight -->
MD));

        $errors = $result['errors'];
        self::assertStringContainsString(
            'marker must be at the end of a bullet',
            $errors[0] ?? '',
        );
        self::assertStringContainsString(
            'highlights are not allowed in this subsection',
            $errors[1] ?? '',
        );
        self::assertSame(
            [],
            $result['releases'],
        );
    }

    public function testRejectsNonBulletContentEmptySectionsAndInvalidDates(): void
    {
        $parser = $this->parser();
        $result = $parser->parseContent($this->changelog(<<<'MD'
### Unreleased

#### Added
A paragraph instead of a bullet.

#### Fixed

### [v5.12.0](https://example.test/v5.12.0) (2026-02-30)

#### Added
* A change.
MD));

        $errors = $result['errors'];
        self::assertStringContainsString(
            'content is not a bullet list item',
            $errors[0] ?? '',
        );
        self::assertStringContainsString(
            'subsection "Added" has no entries',
            $errors[1] ?? '',
        );
        self::assertStringContainsString(
            'subsection "Fixed" has no entries',
            $errors[2] ?? '',
        );
        self::assertStringContainsString(
            'invalid publication date',
            $errors[3] ?? '',
        );
        self::assertSame(
            [],
            $result['releases'],
        );
    }

    public function testReportsDuplicateVersionsAndMistypedSubsections(): void
    {
        $parser = $this->parser();
        $result = $parser->parseContent($this->changelog(<<<'MD'
### [v5.12.0](https://example.test/v5.12.0) (2026-12-28)

#### Addded
* A change under a misspelled subsection.

### [v5.13.0](https://example.test/v5.13.0) (2026-12-29)

#### Added
* First copy.

### [v5.13.0](https://example.test/v5.13.0) (2026-12-30)

#### Added
* Second copy.
MD));

        self::assertCount(
            1,
            $result['releases'],
        );
        self::assertSame(
            'v5.13.0',
            $result['releases'][0]->version,
        );
        self::assertStringContainsString(
            'unknown subsection "Addded"',
            $result['errors'][0] ?? '',
        );
        self::assertStringContainsString(
            'duplicate release version',
            $result['errors'][1] ?? '',
        );
    }

    public function testParsesAgainWhenTheChangelogContentChanges(): void
    {
        $path = tempnam(
            sys_get_temp_dir(),
            'radix-changelog-',
        );
        self::assertNotFalse($path);

        try {
            file_put_contents(
                $path,
                $this->changelog(<<<'MD'
### [v5.12.0](https://example.test/v5.12.0) (2026-12-28)

#### Added
* First release.
MD),
            );
            $parser = new ChangelogParser(
                $path,
                new ArrayAdapter(),
            );

            self::assertSame(
                ['v5.12.0'],
                array_map(
                    static fn (Release $release): string => $release->version,
                    $parser->parse(),
                ),
            );

            file_put_contents(
                $path,
                $this->changelog(<<<'MD'
### [v5.13.0](https://example.test/v5.13.0) (2026-12-29)

#### Added
* Second release.
MD),
            );

            self::assertSame(
                ['v5.13.0'],
                array_map(
                    static fn (Release $release): string => $release->version,
                    $parser->parse(),
                ),
            );
        } finally {
            unlink($path);
        }
    }

    public function testTheRepositoryChangelogIsValid(): void
    {
        $path = dirname(
            __DIR__,
            4,
        ) . '/CHANGELOG.md';
        $content = file_get_contents($path);
        self::assertNotFalse($content);

        $parser = new ChangelogParser(
            $path,
            new ArrayAdapter(),
        );
        self::assertSame(
            [],
            $parser->parseContent($content)['errors'],
        );
    }

    private function parser(): ChangelogParser
    {
        return new ChangelogParser(
            '/unused',
            new ArrayAdapter(),
        );
    }

    private function changelog(string $body): string
    {
        return "## radix\n\n" . $body . "\n\n## GEWISWEB\n\n### [v4.0.0](https://example.test/v4) (2026-01-01)\n";
    }
}
