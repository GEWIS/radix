<?php

declare(strict_types=1);

namespace App\Tests\Security\User;

use App\Security\User\OidcHttpClient;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class OidcHttpClientTest extends TestCase
{
    public function testItRewritesTheConfiguredPrefix(): void
    {
        $urls = [];
        $headers = [];
        $client = new OidcHttpClient(
            new MockHttpClient(
                static function (string $method, string $url, array $options) use (&$urls, &$headers): MockResponse {
                    $urls[] = $url;
                    $headers[] = $options['headers'];

                    return new MockResponse('{}');
                },
            ),
            'http://localhost:9000',
            'http://authentik:9000',
        );

        $client->request(
            'GET',
            'http://localhost:9000/application/o/radix/.well-known/openid-configuration',
        );

        self::assertSame(
            ['http://authentik:9000/application/o/radix/.well-known/openid-configuration'],
            $urls,
        );
        self::assertCount(
            1,
            $headers,
        );
        self::assertContains(
            'Host: localhost:9000',
            $headers[0],
        );
    }

    public function testItLeavesOtherUrlsUnchanged(): void
    {
        $requested = [];
        $client = new OidcHttpClient(
            new MockHttpClient(
                static function (string $method, string $url) use (&$requested): MockResponse {
                    $requested[] = $url;

                    return new MockResponse('{}');
                },
            ),
            'http://localhost:9000',
            'http://authentik:9000',
        );

        $client->request(
            'GET',
            'https://example.com/token',
        );

        self::assertSame(
            ['https://example.com/token'],
            $requested,
        );
    }

    public function testItDoesNotRewriteWithoutAnInternalUrl(): void
    {
        $requested = [];
        $client = new OidcHttpClient(
            new MockHttpClient(
                static function (string $method, string $url) use (&$requested): MockResponse {
                    $requested[] = $url;

                    return new MockResponse('{}');
                },
            ),
            '',
            '',
        );

        $client->request(
            'GET',
            'http://localhost:9000/token',
        );

        self::assertSame(
            ['http://localhost:9000/token'],
            $requested,
        );
    }

    public function testItDoesNotRewriteWhenPublicAndInternalUrlsMatch(): void
    {
        $requested = [];
        $client = new OidcHttpClient(
            new MockHttpClient(
                static function (string $method, string $url) use (&$requested): MockResponse {
                    $requested[] = $url;

                    return new MockResponse('{}');
                },
            ),
            'https://sso.gewis.nl',
            'https://sso.gewis.nl/',
        );

        $client->request(
            'GET',
            'https://sso.gewis.nl/application/o/radix/.well-known/openid-configuration',
        );

        self::assertSame(
            ['https://sso.gewis.nl/application/o/radix/.well-known/openid-configuration'],
            $requested,
        );
    }
}
