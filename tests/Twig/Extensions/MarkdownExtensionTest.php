<?php

declare(strict_types=1);

namespace App\Tests\Twig\Extensions;

use App\Twig\Extensions\MarkdownExtension;
use PHPUnit\Framework\TestCase;

/**
 * A comment is written with four buttons, three of which Markdown has syntax for. The fourth writes a `<u>` tag into
 * text that is otherwise escaped from end to end, so these pin what does and does not become an underline again.
 */
final class MarkdownExtensionTest extends TestCase
{
    /** The address of an image a company has stored, in the shape the pipeline stores and serves it. */
    private const string STORED_URL = '/img/w1280/career/5/content/'
        . '0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef.jpg';

    /** The address of an image stored under another company's directory, which company 5 may not embed. */
    private const string OTHER_COMPANY_URL = '/img/w1280/career/6/content/'
        . '0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef.jpg';

    private function comment(string $text): string
    {
        return new MarkdownExtension()->markdownComment($text);
    }

    public function testUnderlinesWhatTheEditorWrote(): void
    {
        self::assertSame(
            "<p>Really <u>not</u> done</p>\n",
            $this->comment('Really <u>not</u> done'),
        );
    }

    /**
     * A tag written inside code is shown rather than used, so it stays text.
     */
    public function testLeavesTheTagAloneInsideCode(): void
    {
        self::assertSame(
            "<p>Write <code>&lt;u&gt;this&lt;/u&gt;</code> for it</p>\n",
            $this->comment('Write `<u>this</u>` for it'),
        );
    }

    /**
     * An opening tag without a closing tag would otherwise underline everything after the comment.
     */
    public function testLeavesAnUnpairedTagAsText(): void
    {
        self::assertSame(
            "<p>Half a tag &lt;u&gt; and no more</p>\n",
            $this->comment('Half a tag <u> and no more'),
        );
    }

    /**
     * The excerpt is what a share card and a list row show, so it is one line of text however the source was laid out.
     */
    public function testAnExcerptIsPlainTextOnOneLine(): void
    {
        $extension = new MarkdownExtension();

        self::assertSame(
            'Tom & Jerry meet at the bar. Bring a friend.',
            $extension->htmlExcerpt(
                "<h1>Tom &amp; Jerry</h1>\n<p>meet at   the <em>bar</em>.</p>\n\n<p>Bring a\nfriend.</p>",
                200,
            ),
        );
        self::assertSame(
            'Tom & Jerry meet at the bar. Bring a friend.',
            $extension->markdownExcerpt(
                "# Tom & Jerry\n\nmeet at   the *bar*.\n\nBring a\nfriend.",
                200,
            ),
        );
        self::assertSame(
            'Tom & Jerry...',
            $extension->htmlExcerpt(
                '<p>Tom &amp; Jerry meet at the bar.</p>',
                12,
            ),
        );
    }

    public function testAdmitsNoAttributesAndNoOtherTags(): void
    {
        self::assertSame(
            "<p>&lt;u onclick=\"x\"&gt;no&lt;/u&gt;</p>\n",
            $this->comment('<u onclick="x">no</u>'),
        );
        self::assertSame(
            "&lt;script&gt;alert()&lt;/script&gt;\n",
            $this->comment('<script>alert()</script>'),
        );
    }

    public function testCareerMarkdownPlacesTheOwnCompanyImage(): void
    {
        $html = new MarkdownExtension()->careerMarkdown(
            '![The office](' . self::STORED_URL . ')',
            5,
        );

        self::assertStringContainsString(
            '<img src="' . self::STORED_URL . '"',
            $html,
        );
    }

    public function testCareerMarkdownLeavesAnotherCompanyImageAsItsSourceText(): void
    {
        $html = new MarkdownExtension()->careerMarkdown(
            '![x](' . self::OTHER_COMPANY_URL . ')',
            5,
        );

        self::assertStringNotContainsString(
            '<img',
            $html,
        );
        self::assertStringContainsString(
            '![x](' . self::OTHER_COMPANY_URL . ')',
            $html,
        );
    }

    public function testTheCareerConverterCacheDoesNotLeakOneCompanyIntoAnother(): void
    {
        $extension = new MarkdownExtension();
        $markdown = '![The office](' . self::STORED_URL . ')';

        self::assertStringContainsString(
            '<img',
            $extension->careerMarkdown(
                $markdown,
                5,
            ),
        );
        self::assertStringNotContainsString(
            '<img',
            $extension->careerMarkdown(
                $markdown,
                6,
            ),
        );
    }

    public function testCareerMarkdownEmbedsAVideoLink(): void
    {
        $html = new MarkdownExtension()->careerMarkdown(
            '[Our talk](https://www.youtube.com/watch?v=dQw4w9WgXcQ)',
            5,
        );

        self::assertStringContainsString(
            'src="https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ"',
            $html,
        );
    }

    public function testThePlainMarkdownFilterStillRefusesImagesAndVideos(): void
    {
        $extension = new MarkdownExtension();

        self::assertStringNotContainsString(
            '<img',
            $extension->markdown('![a cat](https://example.com/cat.png)'),
        );
        self::assertStringNotContainsString(
            '<iframe',
            $extension->markdown('[x](https://www.youtube.com/watch?v=dQw4w9WgXcQ)'),
        );
    }

    public function testTheCareerExcerptIsPlainTextWithoutTheImageSource(): void
    {
        $excerpt = new MarkdownExtension()->careerMarkdownExcerpt(
            '![The office](' . self::STORED_URL . ') We are hiring.',
            200,
            5,
        );

        self::assertStringNotContainsString(
            '/img/',
            $excerpt,
        );
        self::assertStringContainsString(
            'We are hiring.',
            $excerpt,
        );
    }
}
