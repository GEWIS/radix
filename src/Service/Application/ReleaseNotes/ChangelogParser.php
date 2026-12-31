<?php

declare(strict_types=1);

namespace App\Service\Application\ReleaseNotes;

use App\ViewModel\Application\ReleaseNotes\Release;
use DateTimeImmutable;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

use function array_filter;
use function array_flip;
use function array_push;
use function array_slice;
use function array_values;
use function count;
use function explode;
use function file_get_contents;
use function hash_file;
use function implode;
use function is_array;
use function is_file;
use function preg_match;
use function preg_quote;
use function preg_replace;
use function sprintf;
use function str_replace;
use function str_starts_with;
use function substr_count;
use function trim;

/**
 * Reads the radix part of CHANGELOG.md and turns released entries using the canonical subsections into view models.
 * Entries in the old flat format are ignored, so the app does not show history from before the format existed.
 */
final class ChangelogParser
{
    private const string CACHE_KEY = 'release_notes.changelog';
    private const string CACHE_VERSION = '2';

    public const array CATEGORIES = [
        'Security',
        'Added',
        'Changed',
        'Deprecated',
        'Removed',
        'Fixed',
        'Internal',
    ];

    public const string HIGHLIGHT_MARKER = '<!-- highlight -->';

    public function __construct(
        #[Autowire('%kernel.project_dir%/CHANGELOG.md')]
        private readonly string $path,
        #[Autowire(service: 'cache.app')]
        private readonly CacheItemPoolInterface $cache,
    ) {
    }

    /**
     * @return list<Release>
     */
    public function parse(): array
    {
        if (!is_file($this->path)) {
            return [];
        }

        $contentHash = hash_file(
            'sha256',
            $this->path,
        );
        if (false === $contentHash) {
            return [];
        }

        $item = $this->cache->getItem(self::CACHE_KEY);
        $cached = $item->get();
        if (
            $item->isHit()
            && is_array($cached)
            && self::CACHE_VERSION === ($cached['version'] ?? null)
            && $contentHash === ($cached['hash'] ?? null)
            && is_array($cached['releases'] ?? null)
        ) {
            /** @var list<Release> $releases */
            $releases = $cached['releases'];

            return $releases;
        }

        $releases = $this->parseFile();
        $item->set([
            'version' => self::CACHE_VERSION,
            'hash' => $contentHash,
            'releases' => $releases,
        ]);
        $this->cache->save($item);

        return $releases;
    }

    /**
     * @return array{releases: list<Release>, errors: list<string>}
     */
    public function parseContent(string $content): array
    {
        $lines = explode(
            "\n",
            str_replace(
                [
                    "\r\n",
                    "\r",
                ],
                "\n",
                $content,
            ),
        );

        $radixStart = null;
        foreach ($lines as $index => $line) {
            if ('## radix' === trim($line)) {
                $radixStart = $index + 1;
                break;
            }
        }

        if (null === $radixStart) {
            return [
                'releases' => [],
                'errors' => ['Missing "## radix" section.'],
            ];
        }

        $radixEnd = count($lines);
        for ($index = $radixStart; $index < count($lines); ++$index) {
            if (
                str_starts_with(
                    $lines[$index],
                    '## ',
                )
            ) {
                $radixEnd = $index;
                break;
            }
        }

        $blocks = $this->splitIntoBlocks(array_slice(
            $lines,
            $radixStart,
            $radixEnd - $radixStart,
        ));

        $releases = [];
        $errors = [];
        $seenVersions = [];

        foreach ($blocks as [$heading, $blockLines]) {
            if ('Unreleased' === trim($heading)) {
                $result = $this->parseSections(
                    $blockLines,
                    'Unreleased',
                );
                array_push(
                    $errors,
                    ...$result['errors'],
                );

                continue;
            }

            $releaseHeading = $this->parseReleaseHeading($heading);

            if (null === $releaseHeading) {
                $result = $this->parseSections(
                    $blockLines,
                    $heading,
                );

                if ($result['hasHeadings']) {
                    $errors[] = sprintf(
                        'Release heading "%s" does not match the release format.',
                        $heading,
                    );
                }

                continue;
            }

            $result = $this->parseSections(
                $blockLines,
                $releaseHeading['version'],
            );

            if (!$result['hasHeadings']) {
                continue;
            }

            if (isset($seenVersions[$releaseHeading['version']])) {
                $errors[] = sprintf(
                    '%s: duplicate release version.',
                    $releaseHeading['version'],
                );

                continue;
            }

            $seenVersions[$releaseHeading['version']] = true;

            $blockErrors = $result['errors'];
            $publishedAt = $this->parseDate($releaseHeading['date']);
            if (null === $publishedAt) {
                $blockErrors[] = sprintf(
                    '%s: invalid publication date "%s".',
                    $releaseHeading['version'],
                    $releaseHeading['date'],
                );
            }

            if (
                null === $publishedAt
                || [] !== $blockErrors
            ) {
                array_push(
                    $errors,
                    ...$blockErrors,
                );

                continue;
            }

            $releases[] = new Release(
                $releaseHeading['version'],
                $releaseHeading['url'],
                $publishedAt,
                $this->renderSections(
                    $result['sections'],
                    false,
                ),
                $this->renderSections(
                    $result['sections'],
                    true,
                ),
            );
        }

        return [
            'releases' => $releases,
            'errors' => $errors,
        ];
    }

    /**
     * @return list<Release>
     */
    private function parseFile(): array
    {
        $content = file_get_contents($this->path);
        if (false === $content) {
            return [];
        }

        return $this->parseContent($content)['releases'];
    }

    /**
     * @param list<string> $lines
     *
     * @return list<array{0: string, 1: list<string>}>
     */
    private function splitIntoBlocks(array $lines): array
    {
        $blocks = [];
        $heading = null;
        $blockLines = [];

        foreach ($lines as $line) {
            if (
                1 === preg_match(
                    '/^###\s+(.+?)\s*$/',
                    $line,
                    $matches,
                )
            ) {
                if (null !== $heading) {
                    $blocks[] = [
                        $heading,
                        $blockLines,
                    ];
                }

                $heading = $matches[1];
                $blockLines = [];

                continue;
            }

            if (null === $heading) {
                continue;
            }

            $blockLines[] = $line;
        }

        if (null !== $heading) {
            $blocks[] = [
                $heading,
                $blockLines,
            ];
        }

        return $blocks;
    }

    /**
     * @return array{version: string, url: string, date: string}|null
     */
    private function parseReleaseHeading(string $heading): ?array
    {
        if (
            1 !== preg_match(
                '/^\[(?<version>v\d+\.\d+\.\d+(?:-[0-9A-Za-z.-]+)?)\]\((?<url>\S+)\)\s+\((?<date>\d{4}-\d{2}-\d{2})\)$/', // phpcs:ignore Generic.Files.LineLength.TooLong -- the full heading pattern reads better on one line
                trim($heading),
                $matches,
            )
        ) {
            return null;
        }

        return [
            'version' => $matches['version'],
            'url' => $matches['url'],
            'date' => $matches['date'],
        ];
    }

    private function parseDate(string $value): ?DateTimeImmutable
    {
        $date = DateTimeImmutable::createFromFormat(
            '!Y-m-d',
            $value,
        );

        if (
            false === $date
            || $date->format('Y-m-d') !== $value
        ) {
            return null;
        }

        return $date;
    }

    /**
     * @param list<string> $lines
     *
     * @return array{
     *     hasHeadings: bool,
     *     sections: array<string, list<array{text: string, highlight: bool}>>,
     *     errors: list<string>,
     * }
     */
    private function parseSections(
        array $lines,
        string $label,
    ): array {
        $order = array_flip(self::CATEGORIES);
        $sections = [];
        $errors = [];
        $seen = [];
        $hasHeadings = false;
        $lastOrder = -1;
        $current = null;
        $skippingUntilNextHeading = false;

        foreach ($lines as $line) {
            if (
                1 === preg_match(
                    '/^####\s+(.+?)\s*$/',
                    $line,
                    $matches,
                )
            ) {
                $hasHeadings = true;
                $name = trim($matches[1]);
                $skippingUntilNextHeading = false;

                if (!isset($order[$name])) {
                    $errors[] = sprintf(
                        '%s: unknown subsection "%s".',
                        $label,
                        $name,
                    );
                    $current = null;
                    $skippingUntilNextHeading = true;

                    continue;
                }

                if (isset($seen[$name])) {
                    $errors[] = sprintf(
                        '%s: duplicate subsection "%s".',
                        $label,
                        $name,
                    );
                    $current = null;
                    $skippingUntilNextHeading = true;

                    continue;
                }

                if ($order[$name] <= $lastOrder) {
                    $errors[] = sprintf(
                        '%s: subsection "%s" is out of order.',
                        $label,
                        $name,
                    );
                }

                $lastOrder = $order[$name];
                $seen[$name] = true;
                $current = $name;
                $sections[$name] = [];

                continue;
            }

            if (
                '' === trim($line)
                || '---' === trim($line)
                || $skippingUntilNextHeading
            ) {
                continue;
            }

            if (null === $current) {
                $errors[] = sprintf(
                    '%s: content outside a canonical subsection.',
                    $label,
                );

                continue;
            }

            if (
                1 !== preg_match(
                    '/^[*-]\s+(.+)$/',
                    $line,
                    $matches,
                )
            ) {
                $errors[] = sprintf(
                    '%s / %s: content is not a bullet list item.',
                    $label,
                    $current,
                );

                continue;
            }

            $text = trim($matches[1]);
            $markerCount = substr_count(
                $text,
                self::HIGHLIGHT_MARKER,
            );
            $highlight = false;

            if ($markerCount > 1) {
                $errors[] = sprintf(
                    '%s / %s: a bullet has more than one highlight marker.',
                    $label,
                    $current,
                );
            }

            if ($markerCount > 0) {
                $markerPattern = '/\s*' . preg_quote(
                    self::HIGHLIGHT_MARKER,
                    '/',
                ) . '\s*$/';

                if (
                    1 !== preg_match(
                        $markerPattern,
                        $text,
                    )
                ) {
                    $errors[] = sprintf(
                        '%s / %s: the highlight marker must be at the end of a bullet.',
                        $label,
                        $current,
                    );
                } else {
                    $stripped = preg_replace(
                        $markerPattern,
                        '',
                        $text,
                    );
                    $text = trim($stripped ?? $text);
                    $highlight = true;
                }

                if ('Internal' === $current) {
                    $errors[] = sprintf(
                        '%s / Internal: highlights are not allowed in this subsection.',
                        $label,
                    );
                }
            }

            if ('' === $text) {
                $errors[] = sprintf(
                    '%s / %s: a bullet has no text.',
                    $label,
                    $current,
                );

                continue;
            }

            $sections[$current][] = [
                'text' => $text,
                'highlight' => $highlight,
            ];
        }

        foreach ($sections as $name => $items) {
            if ([] !== $items) {
                continue;
            }

            $errors[] = sprintf(
                '%s: subsection "%s" has no entries.',
                $label,
                $name,
            );
        }

        return [
            'hasHeadings' => $hasHeadings,
            'sections' => $sections,
            'errors' => $errors,
        ];
    }

    /**
     * @param array<string, list<array{text: string, highlight: bool}>> $sections
     */
    private function renderSections(
        array $sections,
        bool $onlyHighlights,
    ): string {
        $parts = [];

        foreach (self::CATEGORIES as $category) {
            $items = $sections[$category] ?? [];
            if ($onlyHighlights) {
                $items = array_values(array_filter(
                    $items,
                    static fn (array $item): bool => $item['highlight'],
                ));
            }

            if ([] === $items) {
                continue;
            }

            // CHANGELOG subsections are `####`; in the app they sit below the release heading, so shift one level.
            $lines = [
                '##### ' . $category,
                '',
            ];
            foreach ($items as $item) {
                $lines[] = '* ' . $item['text'];
            }

            $parts[] = implode(
                "\n",
                $lines,
            );
        }

        return implode(
            "\n\n",
            $parts,
        );
    }
}
