<?php

declare(strict_types=1);

namespace App\CommonMark\VideoIframe;

use App\CommonMark\VideoIframe\Parsers\VimeoUrlParser;
use App\CommonMark\VideoIframe\Parsers\YouTubeUrlParser;
use League\CommonMark\Environment\EnvironmentBuilderInterface;
use League\CommonMark\Event\DocumentParsedEvent;
use League\CommonMark\Extension\ExtensionInterface;
use Override;

/**
 * Embeds a link to a YouTube or Vimeo video as a player, so a description can show the video instead of only
 * linking to it. Registered on the converters that render company and vacancy descriptions; the general Markdown
 * keeps links as links.
 */
final readonly class VideoIframeExtension implements ExtensionInterface
{
    #[Override]
    public function register(
        EnvironmentBuilderInterface $environment,
    ): void {
        $environment
            ->addEventListener(
                DocumentParsedEvent::class,
                new VideoIframeProcessor(
                    [
                        new VimeoUrlParser(),
                        new YouTubeUrlParser(),
                    ],
                ),
            )
            ->addRenderer(
                VideoIframe::class,
                new VideoIframeRenderer(),
                10,
            );
    }
}
