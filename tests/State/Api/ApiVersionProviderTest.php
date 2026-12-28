<?php

declare(strict_types=1);

namespace App\Tests\State\Api;

use ApiPlatform\Metadata\Get;
use ApiPlatform\State\ProviderInterface;
use App\EventListener\Api\VendorAcceptListener;
use App\Exception\Api\VersionRemoved;
use App\Service\Api\ApiService;
use App\State\Api\ApiVersion;
use App\State\Api\ApiVersionProvider;
use App\State\Api\ApiVersionRegistry;
use PHLAK\SemVer\Version;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use stdClass;
use Symfony\Component\HttpFoundation\Request;

/**
 * An operation may state the contract versions it exists in. The check runs before the read, so a consumer on an
 * older contract is refused rather than given a document it will misread.
 */
final class ApiVersionProviderTest extends TestCase
{
    public function testAnOperationWithAvailabilityChecksTheNegotiatedVersionFirst(): void
    {
        $request = Request::create('/api/members');
        $request->attributes->set(
            VendorAcceptListener::NEGOTIATED_VERSION,
            '5.0.0',
        );

        $api = $this->apiService();
        $api->expects(self::once())->method('parseVersion')->with('5.0.0')->willReturn(new Version('5.0.0'));

        $provider = $this->provider($api);

        self::assertInstanceOf(
            stdClass::class,
            $provider->provide(
                $this->operation(ApiVersion::INITIAL),
                [],
                ['request' => $request],
            ),
        );
        self::assertSame(
            '5.0.0',
            $request->attributes->get(ApiVersion::RESOLVED_REQUEST_ATTRIBUTE),
        );
    }

    public function testAnOperationWithoutAvailabilityDoesNotCheckAnything(): void
    {
        $api = $this->apiService();
        $api->expects(self::never())->method('parseVersion');

        self::assertInstanceOf(
            stdClass::class,
            $this->provider($api)->provide(new Get()),
        );
    }

    /**
     * Availability that is not a string is not a version to compare against.
     */
    public function testAvailabilityThatIsNotAVersionIsIgnored(): void
    {
        $api = $this->apiService();
        $api->expects(self::never())->method('parseVersion');

        $operation = new Get()->withExtraProperties([ApiVersion::SINCE => ['v5.0.0']]);

        self::assertInstanceOf(
            stdClass::class,
            $this->provider($api)->provide($operation),
        );
    }

    public function testAnUntilBoundIsEnforcedAsWell(): void
    {
        $request = Request::create('/api/members');
        $request->attributes->set(
            VendorAcceptListener::NEGOTIATED_VERSION,
            '6.0.0',
        );

        $api = $this->apiService();
        $api->expects(self::once())->method('parseVersion')->with('6.0.0')->willReturn(new Version('6.0.0'));
        $registry = new ApiVersionRegistry(['5.0.0', '6.0.0']);

        $provider = new ApiVersionProvider(
            $this->decorated(),
            $api,
            $registry,
        );

        $this->expectException(VersionRemoved::class);

        $provider->provide(
            new Get()->withExtraProperties([
                ApiVersion::SINCE => 'v5.0.0',
                ApiVersion::UNTIL => 'v6.0.0',
            ]),
            [],
            ['request' => $request],
        );
    }

    public function testWithoutARequestNothingWasNegotiated(): void
    {
        $api = $this->apiService();
        $api->expects(self::once())->method('parseVersion')->with(null)->willReturn(new Version('5.0.0'));

        $this->provider($api)->provide($this->operation(ApiVersion::INITIAL));
    }

    public function testARequestThatNegotiatedNothingPassesNullOn(): void
    {
        $api = $this->apiService();
        $api->expects(self::once())->method('parseVersion')->with(null)->willReturn(new Version('5.0.0'));

        $this->provider($api)->provide(
            $this->operation(ApiVersion::INITIAL),
            [],
            ['request' => Request::create('/api/members')],
        );
    }

    public function testAnUnversionedOperationResolvesASupportedVersionWhenSent(): void
    {
        $request = Request::create('/api/members');
        $request->attributes->set(
            VendorAcceptListener::NEGOTIATED_VERSION,
            '5.10.0',
        );

        $api = $this->apiService();
        $api->expects(self::once())
            ->method('tryParseVersion')
            ->with('5.10.0')
            ->willReturn(new Version('5.10.0'));

        $this->provider($api)->provide(
            new Get(),
            [],
            ['request' => $request],
        );

        self::assertSame(
            '5.10.0',
            $request->attributes->get(ApiVersion::RESOLVED_REQUEST_ATTRIBUTE),
        );
    }

    public function testAnUnversionedOperationIgnoresAnUnsupportedVersion(): void
    {
        $request = Request::create('/api/members');
        $request->attributes->set(
            VendorAcceptListener::NEGOTIATED_VERSION,
            '4.3.3',
        );

        $api = $this->apiService();
        $api->expects(self::once())
            ->method('tryParseVersion')
            ->with('4.3.3')
            ->willReturn(new Version('4.3.3'));

        $this->provider($api)->provide(
            new Get(),
            [],
            ['request' => $request],
        );

        self::assertNull(
            $request->attributes->get(ApiVersion::RESOLVED_REQUEST_ATTRIBUTE),
        );
    }

    private function provider(ApiService $api): ApiVersionProvider
    {
        return new ApiVersionProvider(
            $this->decorated(),
            $api,
            new ApiVersionRegistry(['5.0.0', '5.10.0']),
        );
    }

    /**
     * @return ProviderInterface<object>
     */
    private function decorated(): ProviderInterface
    {
        $decorated = self::createStub(ProviderInterface::class);
        $decorated->method('provide')->willReturn(new stdClass());

        return $decorated;
    }

    private function apiService(): ApiService&MockObject
    {
        return $this->createMock(ApiService::class);
    }

    private function operation(string $since): Get
    {
        return new Get()->withExtraProperties([ApiVersion::SINCE => $since]);
    }
}
