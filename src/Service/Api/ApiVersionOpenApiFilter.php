<?php

declare(strict_types=1);

namespace App\Service\Api;

use ApiPlatform\Metadata\HttpOperation;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use ApiPlatform\Metadata\Resource\Factory\ResourceNameCollectionFactoryInterface;
use ApiPlatform\OpenApi\Model\Operation as OpenApiOperation;
use ApiPlatform\OpenApi\Model\PathItem;
use ApiPlatform\OpenApi\Model\Paths;
use ApiPlatform\OpenApi\OpenApi;
use App\State\Api\ApiContractVersion;
use App\State\Api\ApiVersion;
use App\State\Api\ApiVersionAvailability;
use ArrayObject;
use ReflectionClass;
use ReflectionNamedType;
use ReflectionProperty;
use Symfony\Component\Serializer\Attribute\SerializedName;

use function array_filter;
use function array_key_exists;
use function array_values;
use function class_exists;
use function is_array;
use function is_string;
use function str_starts_with;
use function strtoupper;

final readonly class ApiVersionOpenApiFilter
{
    public function __construct(
        private ResourceNameCollectionFactoryInterface $resourceNames,
        private ResourceMetadataCollectionFactoryInterface $resourceMetadata,
    ) {
    }

    public function filter(
        OpenApi $openApi,
        ApiContractVersion $version,
    ): OpenApi {
        $operations = $this->operationsByRoute();
        $classesByShortName = $this->classesByShortName();
        $paths = new Paths();

        foreach ($openApi->getPaths()->getPaths() as $path => $pathItem) {
            $path = (string) $path;
            $filtered = $this->filterPathItem(
                $pathItem,
                $path,
                $version,
                $operations,
            );

            if (null === $filtered) {
                continue;
            }

            $paths->addPath(
                $path,
                $filtered,
            );
        }

        $openApi = $openApi->withPaths($paths);
        $components = $openApi->getComponents();
        $schemas = $components->getSchemas();

        if (null === $schemas) {
            return $openApi;
        }

        foreach ($schemas as $name => $schema) {
            if (
                !is_string($name)
                || !isset($classesByShortName[$name])
            ) {
                continue;
            }

            $schema = $this->toArray($schema);

            if (!is_array($schema)) {
                continue;
            }

            $schemas[$name] = $this->filterSchema(
                $schema,
                $classesByShortName[$name],
                $version,
                [],
            );
        }

        return $openApi->withComponents(
            $components->withSchemas($schemas),
        );
    }

    /**
     * @return array<string, Operation>
     */
    private function operationsByRoute(): array
    {
        $operations = [];

        foreach ($this->resourceNames->create() as $resourceClass) {
            foreach ($this->resourceMetadata->create($resourceClass) as $resource) {
                foreach ($resource->getOperations() ?? [] as $operation) {
                    if (!$operation instanceof HttpOperation) {
                        continue;
                    }

                    $uriTemplate = $operation->getUriTemplate();

                    if (!is_string($uriTemplate)) {
                        continue;
                    }

                    $path = str_starts_with(
                        $uriTemplate,
                        '/api',
                    )
                        ? $uriTemplate
                        : '/api' . $uriTemplate;
                    $operations[strtoupper($operation->getMethod()) . ' ' . $path] = $operation;
                }
            }
        }

        return $operations;
    }

    /**
     * @return array<string, string>
     */
    private function classesByShortName(): array
    {
        $classes = [];

        foreach ($this->resourceNames->create() as $resourceClass) {
            if (!class_exists($resourceClass)) {
                continue;
            }

            $collection = $this->resourceMetadata->create($resourceClass);
            $shortName = null;

            foreach ($collection as $resource) {
                $shortName = $resource->getShortName();

                if (is_string($shortName)) {
                    break;
                }
            }

            if (!is_string($shortName)) {
                $shortName = new ReflectionClass($resourceClass)->getShortName();
            }

            $classes[$shortName] = $resourceClass;
        }

        return $classes;
    }

    /**
     * @param array<string, Operation> $operations
     */
    private function filterPathItem(
        PathItem $pathItem,
        string $path,
        ApiContractVersion $version,
        array $operations,
    ): ?PathItem {
        $filtered = new PathItem(
            ref: $pathItem->getRef(),
            summary: $pathItem->getSummary(),
            description: $pathItem->getDescription(),
            get: $this->available(
                $pathItem->getGet(),
                'GET',
                $path,
                $version,
                $operations,
            ),
            put: $this->available(
                $pathItem->getPut(),
                'PUT',
                $path,
                $version,
                $operations,
            ),
            post: $this->available(
                $pathItem->getPost(),
                'POST',
                $path,
                $version,
                $operations,
            ),
            delete: $this->available(
                $pathItem->getDelete(),
                'DELETE',
                $path,
                $version,
                $operations,
            ),
            options: $pathItem->getOptions(),
            head: $this->available(
                $pathItem->getHead(),
                'HEAD',
                $path,
                $version,
                $operations,
            ),
            patch: $this->available(
                $pathItem->getPatch(),
                'PATCH',
                $path,
                $version,
                $operations,
            ),
            trace: $this->available(
                $pathItem->getTrace(),
                'TRACE',
                $path,
                $version,
                $operations,
            ),
            servers: $pathItem->getServers(),
            parameters: $pathItem->getParameters(),
            query: $pathItem->getQuery(),
            additionalOperations: $pathItem->getAdditionalOperations(),
        );

        if (
            null === $filtered->getGet()
            && null === $filtered->getPut()
            && null === $filtered->getPost()
            && null === $filtered->getDelete()
            && null === $filtered->getOptions()
            && null === $filtered->getHead()
            && null === $filtered->getPatch()
            && null === $filtered->getTrace()
            && null === $filtered->getQuery()
            && null === $filtered->getAdditionalOperations()
        ) {
            return null;
        }

        return $filtered;
    }

    /**
     * @param array<string, Operation> $operations
     */
    private function available(
        ?OpenApiOperation $operation,
        string $method,
        string $path,
        ApiContractVersion $version,
        array $operations,
    ): ?OpenApiOperation {
        if (null === $operation) {
            return null;
        }

        $metadata = $operations[$method . ' ' . $path] ?? null;

        if (null === $metadata) {
            return $operation;
        }

        $extra = $metadata->getExtraProperties();
        $since = $extra[ApiVersion::SINCE] ?? null;
        $until = $extra[ApiVersion::UNTIL] ?? null;

        if (
            (!is_string($since) && !is_string($until))
            || $version->permits(
                is_string($since) ? $since : null,
                is_string($until) ? $until : null,
            )
        ) {
            return $operation;
        }

        return null;
    }

    /**
     * @param array<string, mixed> $schema
     * @param array<string, true>  $seen
     *
     * @return array<string, mixed>
     */
    private function filterSchema(
        array $schema,
        string $class,
        ApiContractVersion $version,
        array $seen,
    ): array {
        if (
            !class_exists($class)
            || isset($seen[$class])
            || !isset($schema['properties'])
            || !is_array($schema['properties'])
        ) {
            return $schema;
        }

        $seen[$class] = true;
        $reflection = new ReflectionClass($class);

        foreach ($reflection->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
            $wireName = $this->wireName($property);

            if (
                !array_key_exists(
                    $wireName,
                    $schema['properties'],
                )
            ) {
                continue;
            }

            $availability = $property->getAttributes(ApiVersionAvailability::class);

            if (
                [] !== $availability
                && !$availability[0]->newInstance()->permits($version)
            ) {
                unset($schema['properties'][$wireName]);

                if (
                    isset($schema['required'])
                    && is_array($schema['required'])
                ) {
                    $schema['required'] = array_values(
                        array_filter(
                            $schema['required'],
                            static fn (mixed $required): bool => $wireName !== $required,
                        ),
                    );
                }

                continue;
            }

            $type = $property->getType();

            if (
                !$type instanceof ReflectionNamedType
                || $type->isBuiltin()
            ) {
                continue;
            }

            $propertySchema = $schema['properties'][$wireName];

            if (!is_array($propertySchema)) {
                continue;
            }

            $schema['properties'][$wireName] = $this->filterNestedSchema(
                $propertySchema,
                $type->getName(),
                $version,
                $seen,
            );
        }

        return $schema;
    }

    /**
     * @param array<string, mixed> $schema
     * @param array<string, true>  $seen
     *
     * @return array<string, mixed>
     */
    private function filterNestedSchema(
        array $schema,
        string $class,
        ApiContractVersion $version,
        array $seen,
    ): array {
        if (
            isset($schema['properties'])
            && is_array($schema['properties'])
        ) {
            return $this->filterSchema(
                $schema,
                $class,
                $version,
                $seen,
            );
        }

        if (
            'array' === ($schema['type'] ?? null)
            && isset($schema['items'])
            && is_array($schema['items'])
        ) {
            $schema['items'] = $this->filterNestedSchema(
                $schema['items'],
                $class,
                $version,
                $seen,
            );
        }

        return $schema;
    }

    private function toArray(mixed $value): mixed
    {
        if ($value instanceof ArrayObject) {
            return $this->toArray($value->getArrayCopy());
        }

        if (!is_array($value)) {
            return $value;
        }

        foreach ($value as $key => $item) {
            $value[$key] = $this->toArray($item);
        }

        return $value;
    }

    private function wireName(ReflectionProperty $property): string
    {
        $serializedName = $property->getAttributes(SerializedName::class);

        if ([] === $serializedName) {
            return $property->getName();
        }

        return $serializedName[0]->newInstance()->serializedName;
    }
}
