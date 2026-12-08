<?php

declare(strict_types=1);

namespace App\CommonMark\VideoIframe;

/**
 * The video platforms a description may embed. The embed URL is built here rather than taken from what the author
 * wrote, so only the platform's own player is ever embedded, on the privacy-preserving host where one exists.
 */
enum VideoPlatforms: string
{
    case Vimeo = 'vimeo';
    case YouTube = 'youtube';

    /** The platform's name as it reads in the embed's accessible title. */
    public function label(): string
    {
        return match ($this) {
            self::Vimeo => 'Vimeo',
            self::YouTube => 'YouTube',
        };
    }

    public function getUrl(
        string $identifier,
    ): string {
        return match ($this) {
            self::Vimeo => 'https://player.vimeo.com/video/' . $identifier,
            self::YouTube => 'https://www.youtube-nocookie.com/embed/' . $identifier,
        };
    }
}
