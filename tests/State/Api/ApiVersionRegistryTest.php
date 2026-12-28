<?php

declare(strict_types=1);

namespace App\Tests\State\Api;

use App\Exception\Api\VersionIncompatible;
use App\Exception\Api\VersionRemoved;
use App\State\Api\ApiContractVersion;
use App\State\Api\ApiVersionRegistry;
use PHLAK\SemVer\Version;
use PHPUnit\Framework\TestCase;

final class ApiVersionRegistryTest extends TestCase
{
    public function testVersionsAreSortedAndTheCurrentOneIsTheLast(): void
    {
        $registry = new ApiVersionRegistry(['5.1.0', '5.0.0']);

        self::assertSame(
            '5.0.0',
            $registry->all()[0]->wire,
        );
        self::assertSame(
            '5.1.0',
            $registry->all()[1]->wire,
        );
        self::assertSame(
            '5.1.0',
            $registry->current()->wire,
        );
    }

    public function testASupportedVersionIsFoundExactly(): void
    {
        $registry = new ApiVersionRegistry(['5.0.0']);

        self::assertSame(
            '5.0.0',
            $registry->find(new Version('5.0.0'))?->wire,
        );
        self::assertNull($registry->find(new Version('5.0.1')));
        self::assertNull($registry->find(new Version('5.1.0')));
    }

    public function testAnOperationSinceALaterVersionRefusesAnOlderContract(): void
    {
        $registry = new ApiVersionRegistry(['5.0.0', '5.1.0']);

        $this->expectException(VersionIncompatible::class);
        $this->expectExceptionMessageIsOrContains('API version must be at least 5.1.0, but 5.0.0 was given.');

        $registry->assertOperationAvailable(
            'v5.1.0',
            null,
            new Version('5.0.0'),
        );
    }

    public function testAnOperationRemovedInAVersionRefusesThatVersionAndLater(): void
    {
        $registry = new ApiVersionRegistry(['5.0.0', '6.0.0']);

        $this->expectException(VersionRemoved::class);
        $this->expectExceptionMessageIsOrContains('API version must be lower than 6.0.0, but 6.0.0 was given.');

        $registry->assertOperationAvailable(
            'v5.0.0',
            'v6.0.0',
            new Version('6.0.0'),
        );
    }

    public function testAVersionThisServerDoesNotServeIsRefused(): void
    {
        $registry = new ApiVersionRegistry(['5.0.0']);

        $this->expectException(VersionIncompatible::class);
        $this->expectExceptionMessageIsOrContains('API version must be 5.0.0, but 5.1.0 was given.');

        $registry->assertOperationAvailable(
            'v5.0.0',
            null,
            new Version('5.1.0'),
        );
    }

    public function testAVersionBelowTheEarliestSupportedVersionIsRefused(): void
    {
        $registry = new ApiVersionRegistry(['5.0.0']);

        $this->expectException(VersionIncompatible::class);
        $this->expectExceptionMessageIsOrContains('API version must be at least 5.0.0, but 4.3.3 was given.');

        $registry->assertOperationAvailable(
            'v5.0.0',
            null,
            new Version('4.3.3'),
        );
    }

    public function testTheBoundsPermitTheSinceVersionAndExcludeTheUntilVersion(): void
    {
        self::assertFalse(ApiContractVersion::fromWire('5.0.0')->permits('v5.1.0', null));
        self::assertTrue(ApiContractVersion::fromWire('5.1.0')->permits('v5.1.0', null));
        self::assertTrue(ApiContractVersion::fromWire('5.1.0')->permits(null, 'v6.0.0'));
        self::assertFalse(ApiContractVersion::fromWire('6.0.0')->permits(null, 'v6.0.0'));
    }
}
