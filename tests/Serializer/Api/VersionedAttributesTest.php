<?php

declare(strict_types=1);

namespace App\Tests\Serializer\Api;

use App\Serializer\Api\VersionedAttributes;
use App\State\Api\ApiContractVersion;
use App\Tests\Support\Api\ChildFixture;
use App\Tests\Support\Api\NestedFixture;
use App\Tests\Support\Api\UnversionedFixture;
use App\Tests\Support\Api\VersionedFixture;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Serializer\Normalizer\AbstractNormalizer;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;

final class VersionedAttributesTest extends TestCase
{
    public function testAClassWithoutVersionedPropertiesIsNotFiltered(): void
    {
        self::assertNull(
            new VersionedAttributes()->forClass(
                UnversionedFixture::class,
                ApiContractVersion::fromWire('5.0.0'),
            ),
        );
    }

    public function testFuturePropertiesAreExcludedAndRemovedPropertiesCarryTheirOwnBound(): void
    {
        $attributes = new VersionedAttributes()->forClass(
            VersionedFixture::class,
            ApiContractVersion::fromWire('5.0.0'),
        );

        self::assertSame(
            [
                'id',
                'removed',
            ],
            $attributes,
        );

        $next = new VersionedAttributes()->forClass(
            VersionedFixture::class,
            ApiContractVersion::fromWire('5.1.0'),
        );

        self::assertSame(
            [
                'id',
                'introduced',
            ],
            $next,
        );
    }

    public function testNestedVersionedObjectsGetTheirOwnFilter(): void
    {
        $attributes = new VersionedAttributes()->forClass(
            NestedFixture::class,
            ApiContractVersion::fromWire('5.0.0'),
        );

        self::assertSame(
            [
                0 => 'id',
                'child' => ['visible'],
            ],
            $attributes,
        );
    }

    public function testSymfonyAppliesTheNestedFilter(): void
    {
        $attributes = new VersionedAttributes()->forClass(
            NestedFixture::class,
            ApiContractVersion::fromWire('5.0.0'),
        );

        $serializer = new Serializer([new ObjectNormalizer()]);

        self::assertSame(
            [
                'id' => 7,
                'child' => ['visible' => 3],
            ],
            $serializer->normalize(
                new NestedFixture(
                    7,
                    new ChildFixture(
                        3,
                        'later',
                    ),
                ),
                'json',
                [AbstractNormalizer::ATTRIBUTES => $attributes],
            ),
        );
    }
}
