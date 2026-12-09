<?php

declare(strict_types=1);

namespace App\CommonMark\VideoIframe;

use League\CommonMark\Node\Node;
use League\CommonMark\Renderer\ChildNodeRendererInterface;
use League\CommonMark\Renderer\NodeRendererInterface;
use League\CommonMark\Util\HtmlElement;
use Override;
use Stringable;

/**
 * Renders a video as an iframe that keeps its 16:9 shape at any width: the wrapper sets the height as a percentage
 * of the width, and the iframe fills the wrapper absolutely. The iframe is lazy and has an accessible title,
 * because an iframe without one is announced as an unnamed frame.
 */
final readonly class VideoIframeRenderer implements NodeRendererInterface
{
    #[Override]
    public function render(
        Node $node,
        ChildNodeRendererInterface $childRenderer,
    ): Stringable {
        VideoIframe::assertInstanceOf(
            $node,
        );

        // phpcs:ignore SlevomatCodingStandard.Commenting.InlineDocCommentDeclaration.MissingVariable
        /** @var VideoIframe $node */
        $video = $node->getVideo();

        return new HtmlElement(
            'div',
            ['style' => 'position: relative; height: 0; padding-bottom: 56.2493%;'],
            new HtmlElement(
                'iframe',
                [
                    'allowfullscreen' => '1',
                    'loading' => 'lazy',
                    'src' => $video->platform->getUrl(
                        $video->identifier,
                    ),
                    'style' => 'position: absolute; width: 100%; height: 100%; top: 0; left: 0; border: 0;',
                    'title' => $video->platform->label() . ' video',
                ],
            ),
        );
    }
}
