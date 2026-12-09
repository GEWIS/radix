<?php

declare(strict_types=1);

namespace App\CommonMark\CompanyContentImage;

use App\Entity\Application\Enums\ImageVariant;
use App\Service\Application\ImageUrlBuilder;
use League\CommonMark\Extension\CommonMark\Node\Inline\Image;
use League\CommonMark\Node\Inline\Text;
use League\CommonMark\Node\Node;
use League\CommonMark\Renderer\ChildNodeRendererInterface;
use League\CommonMark\Renderer\NodeRendererInterface;
use League\CommonMark\Util\Xml;
use Override;

use function preg_match;
use function sprintf;

/**
 * An image of a company's description becomes an `<img>` when its URL points at that company's own uploads through
 * the image pipeline, and stays literal source text otherwise: a picture that is not this company's own (another
 * company's upload, or a file somewhere on the internet) is never embedded, so the page shows the text that was
 * written rather than a broken or foreign picture.
 */
final readonly class CompanyContentImageRenderer implements NodeRendererInterface
{
    public function __construct(
        private readonly int $companyId,
    ) {
    }

    #[Override]
    public function render(
        Node $node,
        ChildNodeRendererInterface $childRenderer,
    ): string {
        Image::assertInstanceOf(
            $node,
        );

        // phpcs:ignore SlevomatCodingStandard.Commenting.InlineDocCommentDeclaration.MissingVariable
        /** @var Image $node */

        $url = $node->getUrl();

        if (
            !$this->isOwnImage(
                $url,
            )
        ) {
            return sprintf(
                '![%s](%s)',
                Xml::escape(
                    $this->label($node),
                ),
                Xml::escape(
                    $url,
                ),
            );
        }

        return sprintf(
            '<img src="%s" alt="%s" loading="lazy" style="max-width: 100%%">',
            Xml::escape(
                $url,
            ),
            Xml::escape(
                $this->label($node),
            ),
        );
    }

    /**
     * The accessible name of the image: the text between the brackets, or the title when there is no text.
     */
    private function label(
        Image $image,
    ): string {
        $label = '';

        foreach ($image->children() as $child) {
            if (!($child instanceof Text)) {
                continue;
            }

            $label .= $child->getLiteral();
        }

        return '' !== $label
            ? $label
            : ($image->getTitle() ?? '');
    }

    /**
     * The pipeline serves an image only at one of its variants, the path after the variant is only this
     * company's content directory, and the file is only one the pipeline stored: a name of lowercase hex
     * and an extension. The name is matched literally rather than as "anything but a separator": the
     * serving route receives its path percent-decoded, so a name written with encoded separators resolves
     * outside the directory, and a name the pipeline never stored would produce a URL it cannot serve.
     */
    private function isOwnImage(
        string $url,
    ): bool {
        if (
            1 !== preg_match(
                '#\A' . ImageUrlBuilder::SERVING_PREFIX . '([^/]+)/career/' . $this->companyId
                . '/content/[0-9a-f]{64}\.[a-z]+\z#',
                $url,
                $matches,
            )
        ) {
            return false;
        }

        return null !== ImageVariant::tryFrom(
            $matches[1],
        );
    }
}
