<?php

declare(strict_types=1);

namespace App\ViewModel\Application\ReleaseNotes;

use DateTimeImmutable;

use function trim;

/**
 * One parsed release entry. The archive and highlight Markdown are already stripped of highlight markers.
 */
final readonly class Release
{
    public function __construct(
        public string $version,
        public string $url,
        public DateTimeImmutable $publishedAt,
        public string $archiveMarkdown,
        public string $highlightsMarkdown,
    ) {
    }

    public function hasHighlights(): bool
    {
        return '' !== trim($this->highlightsMarkdown);
    }
}
