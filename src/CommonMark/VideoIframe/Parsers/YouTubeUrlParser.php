<?php

declare(strict_types=1);

namespace App\CommonMark\VideoIframe\Parsers;

use App\CommonMark\VideoIframe\AbstractVideoUrlParser;
use App\CommonMark\VideoIframe\Video;
use App\CommonMark\VideoIframe\VideoPlatforms;
use Override;

use function preg_match;

/**
 * Matches the forms a YouTube link takes (a watch URL, a share URL, an embed URL or a short youtu.be URL) and
 * extracts the video id from whichever form it is.
 */
final readonly class YouTubeUrlParser extends AbstractVideoUrlParser
{
    // phpcs:ignore Generic.Files.LineLength.TooLong -- splitting the pattern across lines would make it harder to read
    private const string PATTERN = '#(?:m\.)?(?:youtube\.com/(?:watch\?v=|v/|embed/)|youtu\.be/|youtube-nocookie\.com/embed/)([\w-]+)#';

    /**
     * @return non-empty-list<string>
     */
    #[Override]
    protected function hosts(): array
    {
        return [
            'youtube.com',
            'www.youtube.com',
            'm.youtube.com',
            'youtu.be',
            'youtube-nocookie.com',
            'www.youtube-nocookie.com',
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
            VideoPlatforms::YouTube,
            $matches[1],
        );
    }
}
