<?php

declare(strict_types=1);

namespace App\CommonMark\VideoIframe;

/**
 * A video a link in the Markdown points at: the platform it is hosted on and its identifier there.
 */
final readonly class Video
{
    public function __construct(
        public VideoPlatforms $platform,
        public string $identifier,
    ) {
    }
}
