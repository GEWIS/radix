<?php

declare(strict_types=1);

namespace App\Tests\CommonMark\VideoIframe;

use App\CommonMark\VideoIframe\VideoIframeExtension;
use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\MarkdownConverter;
use PHPUnit\Framework\TestCase;

/**
 * A link to a video on YouTube or Vimeo becomes an embedded player; a link to anything else stays a link.
 */
final class VideoIframeTest extends TestCase
{
    public function testAWatchLinkBecomesAYoutubeEmbed(): void
    {
        $html = $this->convert('[Our talk](https://www.youtube.com/watch?v=dQw4w9WgXcQ)');

        self::assertStringContainsString(
            '<iframe',
            $html,
        );
        self::assertStringContainsString(
            'src="https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ"',
            $html,
        );
        self::assertStringNotContainsString(
            '<a href',
            $html,
        );
    }

    public function testAShortLinkBecomesAYoutubeEmbed(): void
    {
        $html = $this->convert('[x](https://youtu.be/dQw4w9WgXcQ)');

        self::assertStringContainsString(
            'src="https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ"',
            $html,
        );
    }

    public function testAVimeoLinkBecomesAVimeoEmbed(): void
    {
        $html = $this->convert('[x](https://vimeo.com/123456789)');

        self::assertStringContainsString(
            'src="https://player.vimeo.com/video/123456789"',
            $html,
        );
    }

    public function testTheEmbedKeepsTheSixteenToNineShape(): void
    {
        $html = $this->convert('[x](https://vimeo.com/123456789)');

        self::assertStringContainsString(
            'padding-bottom: 56.2493%',
            $html,
        );
    }

    public function testAVimeoPathFormKeepsItsWholeId(): void
    {
        self::assertStringContainsString(
            'src="https://player.vimeo.com/video/123456"',
            $this->convert('[x](https://vimeo.com/channels/staffpicks/123456)'),
        );
        self::assertStringContainsString(
            'src="https://player.vimeo.com/video/222"',
            $this->convert('[x](https://vimeo.com/album/111/video/222)'),
        );
        self::assertStringContainsString(
            'src="https://player.vimeo.com/video/333"',
            $this->convert('[x](https://player.vimeo.com/video/333)'),
        );
    }

    public function testALinkToNoKnownPlatformStaysALink(): void
    {
        $html = $this->convert('[The site](https://example.com/watch?v=abc)');

        self::assertStringNotContainsString(
            '<iframe',
            $html,
        );
        self::assertStringContainsString(
            '<a href',
            $html,
        );
    }

    public function testALookAlikeHostIsNotEmbedded(): void
    {
        foreach (
            [
                '[x](https://evilyoutube.com/watch?v=dQw4w9WgXcQ)',
                '[x](https://evilvimeo.com/123456789)',
                '[x](https://example.com/?ref=youtube.com/watch?v=dQw4w9WgXcQ)',
            ] as $markdown
        ) {
            $html = $this->convert($markdown);

            self::assertStringNotContainsString(
                '<iframe',
                $html,
                $markdown . ' points at a host that is not the platform, so it must stay a link.',
            );
        }
    }

    public function testALinkWrittenWithoutASchemeIsEmbedded(): void
    {
        $html = $this->convert('[x](youtube.com/watch?v=dQw4w9WgXcQ)');

        self::assertStringContainsString(
            'src="https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ"',
            $html,
        );
    }

    public function testTheEmbedIsLazyAndCarriesAnAccessibleTitle(): void
    {
        $html = $this->convert('[x](https://www.youtube.com/watch?v=dQw4w9WgXcQ)');

        self::assertStringContainsString(
            'loading="lazy"',
            $html,
        );
        self::assertStringContainsString(
            'title="YouTube video"',
            $html,
        );
    }

    private function convert(
        string $markdown,
    ): string {
        $environment = new Environment();
        $environment->addExtension(new CommonMarkCoreExtension());
        $environment->addExtension(new VideoIframeExtension());

        return new MarkdownConverter($environment)->convert($markdown)->getContent();
    }
}
