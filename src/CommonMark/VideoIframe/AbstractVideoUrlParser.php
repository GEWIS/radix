<?php

declare(strict_types=1);

namespace App\CommonMark\VideoIframe;

use Override;

use function in_array;
use function is_string;
use function parse_url;
use function str_contains;
use function strtolower;

use const PHP_URL_HOST;

/**
 * The host gate every platform parser shares: a link is only embedded when it points at the platform's own host.
 * The pattern alone also matches a look-alike host, because `evilyoutube.com/watch?v=x` contains the substring of
 * a real one, and a URL whose query merely mentions a video platform matches just as well. The gate runs before the
 * pattern, so only a listed host is ever embedded, and then only at that platform's own player.
 */
abstract readonly class AbstractVideoUrlParser implements VideoUrlParserInterface
{
    /**
     * @return non-empty-list<string>
     */
    abstract protected function hosts(): array;

    /** The video the link names, or null when its path and query name none. */
    abstract protected function videoFrom(
        string $url,
    ): ?Video;

    #[Override]
    public function parse(
        string $url,
    ): ?Video {
        $host = $this->host($url);

        if (
            null === $host
            || !in_array(
                $host,
                $this->hosts(),
                true,
            )
        ) {
            return null;
        }

        return $this->videoFrom($url);
    }

    /** A link can be written without a scheme, and parse_url returns no host without one. */
    private function host(
        string $url,
    ): ?string {
        if (
            !str_contains(
                $url,
                '://',
            )
        ) {
            $url = 'https://' . $url;
        }

        $host = parse_url(
            $url,
            PHP_URL_HOST,
        );

        return is_string($host)
            ? strtolower($host)
            : null;
    }
}
