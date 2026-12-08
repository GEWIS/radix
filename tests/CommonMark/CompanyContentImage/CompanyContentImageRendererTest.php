<?php

declare(strict_types=1);

namespace App\Tests\CommonMark\CompanyContentImage;

use App\CommonMark\CompanyContentImage\CompanyContentImageExtension;
use App\CommonMark\CompanyContentImage\CompanyContentImageRenderer;
use InvalidArgumentException;
use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\CommonMark\Node\Inline\Image;
use League\CommonMark\MarkdownConverter;
use League\CommonMark\Node\Block\Paragraph;
use League\CommonMark\Renderer\ChildNodeRendererInterface;
use League\CommonMark\Util\Xml;
use PHPUnit\Framework\TestCase;

/**
 * A company's description may only embed pictures the company itself uploaded: the URL becomes an `<img>` when it
 * points at that company's own uploads through the pipeline, and the image's source text otherwise, so a picture of
 * no company, or of another one, is never embedded.
 */
final class CompanyContentImageRendererTest extends TestCase
{
    private const int COMPANY = 5;

    /** The name the pipeline stores an image under: its content hash, and its extension. */
    private const string STORED_NAME = '0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef.jpg';

    /** The URL a company's own stored image is served at: the serving prefix, a variant, the stored name. */
    private const string OWN_URL = '/img/w1280/career/5/content/' . self::STORED_NAME;

    /** The same kind of image stored under another company's directory, which this company may not embed. */
    private const string OTHER_COMPANY_URL = '/img/w1280/career/6/content/' . self::STORED_NAME;

    public function testTheOwnCompanyImageIsPlaced(): void
    {
        $html = $this->convert('![The office](' . self::OWN_URL . ')');

        self::assertStringContainsString(
            '<img src="' . self::OWN_URL . '" alt="The office" loading="lazy"',
            $html,
        );
    }

    public function testTheTitleStandsInWhenThereIsNoLabel(): void
    {
        $html = $this->convert('![](' . self::OWN_URL . ' "The office")');

        self::assertStringContainsString(
            'alt="The office"',
            $html,
        );
    }

    public function testAnotherCompanyImageIsLeftAsText(): void
    {
        $html = $this->convert('![x](' . self::OTHER_COMPANY_URL . ')');

        self::assertStringNotContainsString(
            '<img',
            $html,
        );
        self::assertStringContainsString(
            '![x](' . self::OTHER_COMPANY_URL . ')',
            $html,
        );
    }

    public function testARemoteImageIsLeftAsText(): void
    {
        $html = $this->convert('![a cat](https://example.com/cat.png)');

        self::assertStringNotContainsString(
            '<img',
            $html,
        );
        self::assertStringContainsString(
            '![a cat](https://example.com/cat.png)',
            $html,
        );
    }

    public function testAPathOfAnotherNamespaceIsLeftAsText(): void
    {
        $html = $this->convert('![x](/img/w1280/pages/images/5/' . self::STORED_NAME . ')');

        self::assertStringNotContainsString(
            '<img',
            $html,
        );
    }

    public function testAVariantThePipelineDoesNotHaveIsLeftAsText(): void
    {
        $html = $this->convert('![x](/img/w999/career/5/content/' . self::STORED_NAME . ')');

        self::assertStringNotContainsString(
            '<img',
            $html,
        );
    }

    public function testAUrlWithAQueryStringIsLeftAsText(): void
    {
        $html = $this->convert('![x](' . self::OWN_URL . '?x=1)');

        self::assertStringNotContainsString(
            '<img',
            $html,
        );
    }

    public function testAPathEscapingOutOfItsDirectoryIsLeftAsText(): void
    {
        $html = $this->convert('![x](/img/w1280/career/5/content/../../6/content/' . self::STORED_NAME . ')');

        self::assertStringNotContainsString(
            '<img',
            $html,
        );
    }

    /**
     * The serving route receives its path percent-decoded, so encoded separators are as much an escape out
     * of the directory as literal ones; a URL that is not the literal address of a stored file stays text.
     */
    public function testAPercentEncodedEscapeOutOfItsDirectoryIsLeftAsText(): void
    {
        foreach (
            [
                '/img/w1280/career/5/content/..%2F..%2F..%2Fphotos%2Falbums%2F2%2Fsecret.jpg',
                '/img/w1280/career/5/content/%2E%2E%2F%2E%2E%2Fphotos%2Falbums%2F2%2Fsecret.jpg',
                '/img/w1280/career/5/content/..%5C..%5Cphotos%5Calbums%5C2%5Csecret.jpg',
            ] as $url
        ) {
            $html = $this->convert('![x](' . $url . ')');

            self::assertStringNotContainsString(
                '<img',
                $html,
                $url . ' names no file the pipeline stored, so it must stay source text.',
            );
        }
    }

    /**
     * The literal fallback writes the URL and label straight into the output, so metacharacters are escaped.
     */
    public function testTheSourceTextIsEscaped(): void
    {
        $renderer = new CompanyContentImageRenderer(
            self::COMPANY,
        );
        $image = new Image(
            'https://example.com/"onmouseover="alert(1)',
            null,
            '<script>',
        );

        $rendered = $renderer->render(
            $image,
            self::createStub(ChildNodeRendererInterface::class),
        );

        self::assertStringNotContainsString(
            '<script>',
            $rendered,
        );
        self::assertStringNotContainsString(
            '"onmouseover',
            $rendered,
        );
        self::assertStringContainsString(
            Xml::escape('<script>'),
            $rendered,
        );
    }

    /**
     * The renderer is registered for images only; reading a URL from any other node would be a type error, so the
     * node is refused before anything is read from it.
     */
    public function testANodeThatIsNotAnImageIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new CompanyContentImageRenderer(
            self::COMPANY,
        )->render(
            new Paragraph(),
            self::createStub(ChildNodeRendererInterface::class),
        );
    }

    private function convert(
        string $markdown,
    ): string {
        $environment = new Environment();
        $environment->addExtension(new CommonMarkCoreExtension());
        $environment->addExtension(new CompanyContentImageExtension(
            self::COMPANY,
        ));

        return new MarkdownConverter($environment)->convert($markdown)->getContent();
    }
}
