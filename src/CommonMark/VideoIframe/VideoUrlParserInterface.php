<?php

declare(strict_types=1);

namespace App\CommonMark\VideoIframe;

interface VideoUrlParserInterface
{
    /**
     * The video a link URL points at, or null when it points at no known platform's video.
     */
    public function parse(
        string $url,
    ): ?Video;
}
