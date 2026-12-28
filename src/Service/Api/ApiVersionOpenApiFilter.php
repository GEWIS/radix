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
use App\State\Api\ApiVersionName;
use ArrayObject;
use ReflectionClass;
use ReflectionNamedType;
use ReflectionProperty;
use Symfony\Component\Serializer\Attribute\SerializedName;

use function array_filter;
use function array_key_exists;
use function array_map;
use function array_pop;
use function array_values;
use function class_exists;
use function explode;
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
            $parameterVersions = $extra[ApiVersion::PARAMETERS] ?? null;

            if (is_array($parameterVersions)) {
                return $this->filterParameters(
                    $operation,
                    $parameterVersions,
                    $version,
                );
            }

            return $operation;
        }

        return null;
    }

    /**
     * @param array<string, mixed> $parameterVersions
     */
    private function filterParameters(
        OpenApiOperation $operation,
        array $parameterVersions,
        ApiContractVersion $version,
    ): OpenApiOperation {
        $parameters = $operation->getParameters();

        if (null === $parameters) {
            return $operation;
        }

        $kept = [];

        foreach ($parameters as $parameter) {
            $metadata = $parameterVersions[$parameter->getName()] ?? null;

            if (is_array($metadata)) {
                $since = $metadata[ApiVersion::SINCE] ?? null;
                $until = $metadata[ApiVersion::UNTIL] ?? null;

                if (
                    !$version->permits(
                        is_string($since) ? $since : null,
                        is_string($until) ? $until : null,
                    )
                ) {
                    continue;
                }
            }

            $kept[] = $parameter;
        }

        return $operation->withParameters($kept);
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
            $currentWireName = $this->currentWireName($property);

            if (
                !array_key_exists(
                    $currentWireName,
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
                unset($schema['properties'][$currentWireName]);

                if (
                    isset($schema['required'])
                    && is_array($schema['required'])
                ) {
                    $schema['required'] = array_values(
                        array_filter(
                            $schema['required'],
                            static fn (mixed $required): bool => $currentWireName !== $required,
                        ),
                    );
                }

                continue;
            }

            $propertySchema = $schema['properties'][$currentWireName];

            if (!is_array($propertySchema)) {
                continue;
            }

            $propertySchema = $this->applyPathRenames(
                $propertySchema,
                $property,
                $version,
            );
            $type = $property->getType();

            if (
                $type instanceof ReflectionNamedType
                && !$type->isBuiltin()
            ) {
                $propertySchema = $this->filterNestedSchema(
                    $propertySchema,
                    $type->getName(),
                    $version,
                    $seen,
                );
            }

            $versionedWireName = $this->versionedWireName(
                $property,
                $version,
            );

            if ($versionedWireName !== $currentWireName) {
                $schema = $this->renameSchemaProperty(
                    $schema,
                    $currentWireName,
                    $versionedWireName,
                    $propertySchema,
                );

                continue;
            }

            $schema['properties'][$currentWireName] = $propertySchema;
        }

        return $schema;
    }

    /**
     * @param array<string, mixed> $schema
     * @param array<string, mixed> $propertySchema
     *
     * @return array<string, mixed>
     */
    private function renameSchemaProperty(
        array $schema,
        string $from,
        string $to,
        array $propertySchema,
    ): array {
        if (
            !isset($schema['properties'])
            || !is_array($schema['properties'])
        ) {
            return $schema;
        }

        $properties = [];

        foreach ($schema['properties'] as $key => $value) {
            $properties[$key === $from ? $to : $key] = $key === $from
                ? $propertySchema
                : $value;
        }

        $schema['properties'] = $properties;

        if (
            isset($schema['required'])
            && is_array($schema['required'])
        ) {
            $schema['required'] = array_values(
                array_map(
                    static fn (mixed $required): mixed => $required === $from ? $to : $required,
                    $schema['required'],
                ),
            );
        }

        return $schema;
    }

    /**
     * @param array<string, mixed> $schema
     *
     * @return array<string, mixed>
     */
    private function applyPathRenames(
        array $schema,
        ReflectionProperty $property,
        ApiContractVersion $version,
    ): array {
        foreach ($property->getAttributes(ApiVersionName::class) as $attribute) {
            $name = $attribute->newInstance();

            if (
                null === $name->path
                || !$name->permits($version)
            ) {
                continue;
            }

            $parts = explode(
                '.',
                $name->path,
            );
            $oldKey = array_pop($parts);
            $node = &$schema;
            $found = null !== $oldKey;

            foreach ($parts as $part) {
                if (
                    !$found
                    || !isset($node[$part])
                    || !is_array($node[$part])
                ) {
                    $found = false;

                    break;
                }

                $node = &$node[$part];
            }

            if (
                !$found
                || !array_key_exists(
                    $oldKey,
                    $node,
                )
            ) {
                unset($node);

                continue;
            }

            $renamed = [];

            foreach ($node as $key => $value) {
                $renamed[$key === $oldKey ? $name->name : $key] = $value;
            }

            $node = $renamed;
            unset($node);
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

    private function currentWireName(ReflectionProperty $property): string
    {
        $serializedName = $property->getAttributes(SerializedName::class);

        if ([] === $serializedName) {
            return $property->getName();
        }

        return $serializedName[0]->newInstance()->serializedName;
    }

    private function versionedWireName(
        ReflectionProperty $property,
        ApiContractVersion $version,
    ): string {
        foreach ($property->getAttributes(ApiVersionName::class) as $attribute) {
            $name = $attribute->newInstance();

            if (
                null === $name->path
                && $name->permits($version)
            ) {
                return $name->name;
            }
        }

        return $this->currentWireName($property);
    }
}
