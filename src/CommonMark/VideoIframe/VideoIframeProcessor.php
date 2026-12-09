<?php

declare(strict_types=1);

namespace App\CommonMark\VideoIframe;

use League\CommonMark\Event\DocumentParsedEvent;
use League\CommonMark\Extension\CommonMark\Node\Inline\Link;

/**
 * Replaces every link that points at a video on a known platform with a {@see VideoIframe}, before rendering. The
 * document is walked once; a link that matches no parser is left as the link it was.
 */
final readonly class VideoIframeProcessor
{
    /** @param list<VideoUrlParserInterface> $parsers */
    public function __construct(
        private readonly array $parsers,
    ) {
    }

    public function __invoke(
        DocumentParsedEvent $event,
    ): void {
        $walker = $event->getDocument()->walker();

        while ($item = $walker->next()) {
            $link = $item->getNode();

            if (!$link instanceof Link) {
                continue;
            }

            foreach ($this->parsers as $parser) {
                $video = $parser->parse(
                    $link->getUrl(),
                );

                if (null === $video) {
                    continue;
                }

                $link->replaceWith(
                    new VideoIframe($video),
                );

                break;
            }
        }
    }
}
