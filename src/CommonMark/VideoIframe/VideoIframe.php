<?php

declare(strict_types=1);

namespace App\CommonMark\VideoIframe;

use League\CommonMark\Node\Node;

/**
 * The node a link to a hosted video is replaced with, so the renderer emits an embed rather than a link.
 */
final class VideoIframe extends Node
{
    public function __construct(
        private readonly Video $video,
    ) {
        parent::__construct();
    }

    public function getVideo(): Video
    {
        return $this->video;
    }
}
