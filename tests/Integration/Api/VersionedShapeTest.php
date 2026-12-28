<?php

declare(strict_types=1);

namespace App\Tests\Integration\Api;

use ApiPlatform\OpenApi\Factory\OpenApiFactoryInterface;
use App\Serializer\Api\VersionedAttributes;
use App\Service\Api\ApiOpenApiFactory;
use App\Service\Api\ApiVersionOpenApiFilter;
use App\State\Api\ApiContractVersion;
use App\State\Api\ApiVersion;
use App\State\Api\ApiVersionRegistry;
use App\Tests\Support\Api\FilteredChildFixture;
use App\Tests\Support\Api\FilteredFixture;
use ArrayObject;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Serializer\Normalizer\AbstractNormalizer;
use Symfony\Component\Serializer\SerializerInterface;

use function array_keys;
use function json_decode;

use const JSON_THROW_ON_ERROR;

/**
 * Exercises the contract split between the original shape and the renamed 5.10.0 shape.
 */
final class VersionedShapeTest extends KernelTestCase
{
    public function testTheSameFixtureSerializesToTheOldAndNewContractShapes(): void
    {
        self::bootKernel();

        $serializer = self::getContainer()->get('serializer');
        self::assertInstanceOf(
            SerializerInterface::class,
            $serializer,
        );

        $fixture = new FilteredFixture(
            7,
            'introduced',
            'removed',
            new FilteredChildFixture(
                11,
                'future',
            ),
        );
        $attributes = new VersionedAttributes();

        $oldJson = $serializer->serialize(
            $fixture,
            'json',
            [
                AbstractNormalizer::ATTRIBUTES => $attributes->forClass(
                    FilteredFixture::class,
                    ApiContractVersion::fromWire('5.0.0'),
                ),
            ],
        );
        $newJson = $serializer->serialize(
            $fixture,
            'json',
            [
                AbstractNormalizer::ATTRIBUTES => $attributes->forClass(
                    FilteredFixture::class,
                    ApiContractVersion::fromWire('5.10.0'),
                ),
            ],
        );

        self::assertSame(
            [
                'id' => 7,
                'removed' => 'removed',
                'child' => ['id' => 11],
            ],
            json_decode(
                $oldJson,
                true,
                512,
                JSON_THROW_ON_ERROR,
            ),
        );
        self::assertSame(
            [
                'id' => 7,
                'introduced' => 'introduced',
                'child' => [
                    'id' => 11,
                    'future' => 'future',
                ],
            ],
            json_decode(
                $newJson,
                true,
                512,
                JSON_THROW_ON_ERROR,
            ),
        );
    }

    public function testTheOpenApiFactoryEmitsBothContractsFromOneServerBuild(): void
    {
        self::bootKernel();

        $inner = self::getContainer()->get('App\\Service\\Api\\ApiOpenApiFactory.inner');
        self::assertInstanceOf(
            OpenApiFactoryInterface::class,
            $inner,
        );

        $filter = self::getContainer()->get(ApiVersionOpenApiFilter::class);
        self::assertInstanceOf(
            ApiVersionOpenApiFilter::class,
            $filter,
        );

        $factory = new ApiOpenApiFactory(
            $inner,
            new ApiVersionRegistry(['5.0.0', '5.10.0']),
            $filter,
        );

        $old = $factory([
            ApiVersion::OPENAPI_VERSION_CONTEXT => '5.0.0',
            'spec_version' => '3.1.0',
        ]);
        $new = $factory([
            ApiVersion::OPENAPI_VERSION_CONTEXT => '5.10.0',
            'spec_version' => '3.1.0',
        ]);

        self::assertSame(
            '5.0.0',
            $old->getInfo()->getVersion(),
        );
        self::assertSame(
            '5.10.0',
            $new->getInfo()->getVersion(),
        );
        self::assertNotNull($old->getPaths()->getPath('/api/organFunctions'));
        self::assertNull($old->getPaths()->getPath('/api/bodyFunctions'));
        self::assertNotNull($new->getPaths()->getPath('/api/bodyFunctions'));
        self::assertNull($new->getPaths()->getPath('/api/organFunctions'));

        $oldActivity = $old->getComponents()->getSchemas()['Activity'] ?? null;
        $newActivity = $new->getComponents()->getSchemas()['Activity'] ?? null;

        if ($oldActivity instanceof ArrayObject) {
            $oldActivity = $oldActivity->getArrayCopy();
        }

        if ($newActivity instanceof ArrayObject) {
            $newActivity = $newActivity->getArrayCopy();
        }

        self::assertIsArray($oldActivity);
        self::assertIsArray($newActivity);
        self::assertContains(
            'organ',
            array_keys($oldActivity['properties'] ?? []),
        );
        self::assertNotContains(
            'body',
            array_keys($oldActivity['properties'] ?? []),
        );
        self::assertContains(
            'body',
            array_keys($newActivity['properties'] ?? []),
        );
        self::assertNotContains(
            'organ',
            array_keys($newActivity['properties'] ?? []),
        );
    }
}
