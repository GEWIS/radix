<?php

declare(strict_types=1);

namespace App\Tests\Service\Api;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use ApiPlatform\Metadata\Resource\Factory\ResourceNameCollectionFactoryInterface;
use ApiPlatform\Metadata\Resource\ResourceMetadataCollection;
use ApiPlatform\Metadata\Resource\ResourceNameCollection;
use ApiPlatform\OpenApi\Model\Components;
use ApiPlatform\OpenApi\Model\Info;
use ApiPlatform\OpenApi\Model\Operation as OpenApiOperation;
use ApiPlatform\OpenApi\Model\PathItem;
use ApiPlatform\OpenApi\Model\Paths;
use ApiPlatform\OpenApi\Model\Schema;
use ApiPlatform\OpenApi\OpenApi;
use App\Service\Api\ApiVersionOpenApiFilter;
use App\State\Api\ApiContractVersion;
use App\State\Api\ApiVersion;
use App\Tests\Support\Api\FilteredFixture;
use ArrayObject;
use PHPUnit\Framework\TestCase;

use function array_keys;
use function array_map;

final class ApiVersionOpenApiFilterTest extends TestCase
{
    public function testAnOperationOutsideTheContractIsRemovedFromTheDocument(): void
    {
        $filter = new ApiVersionOpenApiFilter(
            $this->resourceNames(),
            $this->resourceMetadata(),
        );

        $document = $filter->filter(
            $this->openApi(),
            ApiContractVersion::fromWire('5.0.0'),
        );

        self::assertNull($document->getPaths()->getPath('/api/filtered-fixture'));
        self::assertNotNull($document->getPaths()->getPath('/api/removed-fixture'));
        self::assertNotNull($document->getPaths()->getPath('/api/unversioned-fixture'));
    }

    public function testAnOperationInTheNewerContractSurvives(): void
    {
        $filter = new ApiVersionOpenApiFilter(
            $this->resourceNames(),
            $this->resourceMetadata(),
        );

        $document = $filter->filter(
            $this->openApi(),
            ApiContractVersion::fromWire('5.1.0'),
        );

        self::assertNotNull($document->getPaths()->getPath('/api/filtered-fixture'));
        self::assertNull($document->getPaths()->getPath('/api/removed-fixture'));
        self::assertNotNull($document->getPaths()->getPath('/api/unversioned-fixture'));
    }

    public function testSchemaPropertiesAndNestedObjectsFollowTheContractVersion(): void
    {
        $filter = new ApiVersionOpenApiFilter(
            $this->resourceNames(),
            $this->resourceMetadata(),
        );

        $old = $filter->filter(
            $this->openApi(),
            ApiContractVersion::fromWire('5.0.0'),
        );
        $new = $filter->filter(
            $this->openApi(),
            ApiContractVersion::fromWire('5.1.0'),
        );

        $oldSchema = $this->schema($old);
        $newSchema = $this->schema($new);
        $oldProperties = $oldSchema['properties'] ?? [];
        $newProperties = $newSchema['properties'] ?? [];

        self::assertIsArray($oldProperties);
        self::assertIsArray($newProperties);

        self::assertSame(
            [
                'id',
                'removed',
                'child',
            ],
            array_keys($oldProperties),
        );
        self::assertSame(
            [
                'id',
                'removed',
                'child',
            ],
            $oldSchema['required'] ?? [],
        );
        self::assertSame(
            ['id'],
            $this->childPropertyNames($oldProperties),
        );

        self::assertSame(
            [
                'id',
                'introduced',
                'child',
            ],
            array_keys($newProperties),
        );
        self::assertSame(
            [
                'id',
                'introduced',
                'child',
            ],
            $newSchema['required'] ?? [],
        );
        self::assertSame(
            [
                'id',
                'future',
            ],
            $this->childPropertyNames($newProperties),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function schema(OpenApi $document): array
    {
        $schemas = $document->getComponents()->getSchemas();
        self::assertNotNull($schemas);
        $schema = $schemas['FilteredFixture'] ?? null;

        if ($schema instanceof ArrayObject) {
            $schema = $schema->getArrayCopy();
        }

        self::assertIsArray($schema);

        return $schema;
    }

    /**
     * @param array<string, mixed> $properties
     *
     * @return list<string>
     */
    private function childPropertyNames(array $properties): array
    {
        $child = $properties['child'] ?? null;
        self::assertIsArray($child);
        $childProperties = $child['properties'] ?? null;
        self::assertIsArray($childProperties);

        return array_map(
            static fn (int|string $key): string => (string) $key,
            array_keys($childProperties),
        );
    }

    private function resourceNames(): ResourceNameCollectionFactoryInterface
    {
        $names = self::createStub(ResourceNameCollectionFactoryInterface::class);
        $names->method('create')->willReturn(
            new ResourceNameCollection([FilteredFixture::class]),
        );

        return $names;
    }

    private function resourceMetadata(): ResourceMetadataCollectionFactoryInterface
    {
        $metadata = self::createStub(ResourceMetadataCollectionFactoryInterface::class);
        $metadata->method('create')->willReturnCallback(
            static fn (string $resourceClass): ResourceMetadataCollection => new ResourceMetadataCollection(
                $resourceClass,
                [
                    new ApiResource(
                        shortName: 'FilteredFixture',
                        operations: [
                            new Get(
                                uriTemplate: '/filtered-fixture',
                                extraProperties: [ApiVersion::SINCE => 'v5.1.0'],
                            ),
                            new Get(
                                uriTemplate: '/removed-fixture',
                                extraProperties: [
                                    ApiVersion::SINCE => 'v5.0.0',
                                    ApiVersion::UNTIL => 'v5.1.0',
                                ],
                            ),
                            new Get(uriTemplate: '/unversioned-fixture'),
                        ],
                    ),
                ],
            ),
        );

        return $metadata;
    }

    private function openApi(): OpenApi
    {
        $paths = new Paths();

        foreach (
            [
                '/api/filtered-fixture',
                '/api/removed-fixture',
                '/api/unversioned-fixture',
            ] as $path
        ) {
            $paths->addPath(
                $path,
                new PathItem(get: new OpenApiOperation(operationId: $path)),
            );
        }

        /** @var ArrayObject<string, Schema> $schemas */
        $schemas = new ArrayObject([
            'FilteredFixture' => [
                'type' => 'object',
                'required' => [
                    'id',
                    'introduced',
                    'removed',
                    'child',
                ],
                'properties' => [
                    'id' => ['type' => 'integer'],
                    'introduced' => ['type' => 'string'],
                    'removed' => ['type' => 'string'],
                    'child' => [
                        'type' => 'object',
                        'required' => [
                            'id',
                            'future',
                        ],
                        'properties' => [
                            'id' => ['type' => 'integer'],
                            'future' => ['type' => 'string'],
                        ],
                    ],
                ],
            ],
        ]);

        return new OpenApi(
            new Info(
                title: 'Fixture',
                version: '5.0.0',
            ),
            [],
            $paths,
            new Components($schemas),
        );
    }
}
