<?php

declare(strict_types=1);

namespace App\CommonMark\VideoIframe\Parsers;

use App\CommonMark\VideoIframe\AbstractVideoUrlParser;
use App\CommonMark\VideoIframe\Video;
use App\CommonMark\VideoIframe\VideoPlatforms;
use Override;

use function preg_match;

/**
 * Matches the forms a Vimeo link takes (a bare numeric video URL, a user or channel path, an album path, a group
 * path or a player URL) and extracts the numeric video id from whichever form it is. The path forms are optional,
 * so a bare `vimeo.com/{id}` matches as well.
 */
final readonly class VimeoUrlParser extends AbstractVideoUrlParser
{
    // phpcs:ignore Generic.Files.LineLength.TooLong -- splitting the pattern across lines would make it harder to read
    private const string PATTERN = '#(?:vimeo\.com/(?:[^/]+/[^/]+/video/|album/[^/]+/video/|channels/[^/]+/|groups/[^/]+/videos/|ondemand/[^/]+/)?|player\.vimeo\.com/video/)(\d+)#';

    /**
     * @return non-empty-list<string>
     */
    #[Override]
    protected function hosts(): array
    {
        return [
            'vimeo.com',
            'www.vimeo.com',
            'player.vimeo.com',
        ];
    }

    #[Override]
    protected function videoFrom(
        string $url,
    ): ?Video {
        if (
            1 !== preg_match(
                self::PATTERN,
                $url,
                $matches,
            )
        ) {
            return null;
        }

        return new Video(
            VideoPlatforms::Vimeo,
            $matches[1],
        );
    }
}
