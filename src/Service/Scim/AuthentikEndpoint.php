<?php

declare(strict_types=1);

namespace App\Service\Scim;

use LogicException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

use function in_array;
use function parse_url;
use function rtrim;
use function sprintf;

use const PHP_URL_HOST;
use const PHP_URL_PATH;
use const PHP_URL_SCHEME;
use const PHP_URL_USER;

/**
 * The address the application uses to reach Authentik. Development uses the compose service
 * name; production defaults to the public address. Every SCIM source URL derives from it.
 */
final readonly class AuthentikEndpoint
{
    /**
     * The hosts that may be reached over plain http in development and test: the compose
     * service, localhost for a CI job or an opt-in local run, and the host gateway.
     */
    public const array ALLOWED_DEVELOPMENT_HOSTS = [
        'localhost',
        '127.0.0.1',
        'host.docker.internal',
        'authentik',
    ];

    public function __construct(
        #[Autowire(env: 'AUTHENTIK_INTERNAL_URL')]
        private string $url,
    ) {
    }

    public function baseUrl(): string
    {
        return rtrim(
            $this->url,
            '/',
        );
    }

    public function scimBaseUrl(string $source = 'radix'): string
    {
        return sprintf(
            '%s/source/scim/%s/v2',
            $this->baseUrl(),
            $source,
        );
    }

    public function host(): string
    {
        return (string) parse_url(
            $this->baseUrl(),
            PHP_URL_HOST,
        );
    }

    public function isAllowedDevelopmentHost(): bool
    {
        return in_array(
            $this->host(),
            self::ALLOWED_DEVELOPMENT_HOSTS,
            true,
        );
    }

    /**
     * Refuses an endpoint the bearer token must not travel to: production requires HTTPS, and
     * elsewhere plain http is limited to the development and CI hosts.
     */
    public function assertSafe(string $environment): void
    {
        if ('' === $this->baseUrl()) {
            throw new LogicException(
                'AUTHENTIK_INTERNAL_URL is empty; set the address the application uses to reach Authentik.',
            );
        }

        $scheme = parse_url(
            $this->baseUrl(),
            PHP_URL_SCHEME,
        );
        $host = parse_url(
            $this->baseUrl(),
            PHP_URL_HOST,
        );
        $user = parse_url(
            $this->baseUrl(),
            PHP_URL_USER,
        );
        $path = parse_url(
            $this->baseUrl(),
            PHP_URL_PATH,
        );

        if (
            null === $host
            || null !== $user
            || (null !== $path && '' !== $path && '/' !== $path)
            || !in_array(
                $scheme,
                [
                    'http',
                    'https',
                ],
                true,
            )
        ) {
            throw new LogicException(sprintf(
                'AUTHENTIK_INTERNAL_URL is not a usable endpoint: %s',
                $this->baseUrl(),
            ));
        }

        if ('http' !== $scheme) {
            return;
        }

        if (
            !in_array(
                $environment,
                [
                    'dev',
                    'test',
                ],
                true,
            )
        ) {
            throw new LogicException(sprintf(
                'AUTHENTIK_INTERNAL_URL must use https outside development and test: %s',
                $this->baseUrl(),
            ));
        }

        if (!$this->isAllowedDevelopmentHost()) {
            throw new LogicException(sprintf(
                'AUTHENTIK_INTERNAL_URL uses plain http for a host outside the development stack: %s',
                $this->baseUrl(),
            ));
        }
    }
}
