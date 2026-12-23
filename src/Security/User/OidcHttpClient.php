<?php

declare(strict_types=1);

namespace App\Security\User;

use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\HttpClient\ResponseStreamInterface;

use function is_array;
use function is_int;
use function parse_url;
use function rtrim;
use function str_starts_with;
use function strlen;
use function substr;

use const PHP_URL_HOST;
use const PHP_URL_PORT;

/**
 * Rewrites the OIDC provider's public URL to the address the application uses to reach it.
 * The discovery document and the browser use the public URL; in development the application
 * reaches the compose service by name instead. A deployment whose public and internal addresses
 * match leaves the requests unchanged.
 */
final readonly class OidcHttpClient implements HttpClientInterface
{
    public function __construct(
        private HttpClientInterface $inner,
        private string $publicUrl,
        private string $internalUrl,
    ) {
    }

    /**
     * @param array<mixed> $options
     */
    public function request(
        string $method,
        string $url,
        array $options = [],
    ): ResponseInterface {
        $publicUrl = rtrim(
            $this->publicUrl,
            '/',
        );
        $internalUrl = rtrim(
            $this->internalUrl,
            '/',
        );
        if (
            '' !== $publicUrl
            && '' !== $internalUrl
            && $publicUrl !== $internalUrl
            && str_starts_with(
                $url,
                $publicUrl,
            )
        ) {
            if (!is_array($options['headers'] ?? null)) {
                $options['headers'] = [];
            }

            $options['headers']['Host'] = $this->hostHeader($url);

            $url = $internalUrl . substr(
                $url,
                strlen($publicUrl),
            );
        }

        return $this->inner->request(
            $method,
            $url,
            $options,
        );
    }

    public function stream(
        ResponseInterface|iterable $responses,
        ?float $timeout = null,
    ): ResponseStreamInterface {
        return $this->inner->stream(
            $responses,
            $timeout,
        );
    }

    /**
     * @param array<mixed> $options
     */
    public function withOptions(array $options): static
    {
        return new self(
            $this->inner->withOptions($options),
            $this->publicUrl,
            $this->internalUrl,
        );
    }

    private function hostHeader(string $url): string
    {
        $host = (string) parse_url(
            $url,
            PHP_URL_HOST,
        );
        $port = parse_url(
            $url,
            PHP_URL_PORT,
        );

        return is_int($port)
            ? $host . ':' . $port
            : $host;
    }
}
