<?php

declare(strict_types=1);

namespace App\Serializer\Api;

use App\State\Api\ApiContractVersion;
use App\State\Api\ApiVersionAvailability;
use ReflectionClass;
use ReflectionNamedType;
use ReflectionProperty;

use function class_exists;

final readonly class VersionedAttributes
{
    /**
     * The Symfony `attributes` context value for a resource at a contract version, or null when no property needs
     * filtering. Nested DTO properties carry their own filter; scalar properties stay in the flat list.
     *
     * @return array<int|string, mixed>|null
     */
    public function forClass(
        string $class,
        ApiContractVersion $version,
    ): ?array {
        return $this->filter(
            $class,
            $version,
            [],
        );
    }

    /**
     * @param array<string, true> $seen
     *
     * @return array<int|string, mixed>|null
     */
    private function filter(
        string $class,
        ApiContractVersion $version,
        array $seen,
    ): ?array {
        if (
            !class_exists($class)
            || isset($seen[$class])
        ) {
            return null;
        }

        $seen[$class] = true;
        $reflection = new ReflectionClass($class);
        $attributes = [];
        $filtered = false;

        foreach ($reflection->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
            $availability = $property->getAttributes(ApiVersionAvailability::class);

            if ([] !== $availability) {
                $attribute = $availability[0]->newInstance();

                if (!$attribute->permits($version)) {
                    $filtered = true;

                    continue;
                }
            }

            $nested = null;
            $type = $property->getType();

            if (
                $type instanceof ReflectionNamedType
                && !$type->isBuiltin()
                && class_exists($type->getName())
            ) {
                $nested = $this->filter(
                    $type->getName(),
                    $version,
                    $seen,
                );
            }

            if (null !== $nested) {
                $attributes[$property->getName()] = $nested;
                $filtered = true;

                continue;
            }

            $attributes[] = $property->getName();
        }

        return $filtered
            ? $attributes
            : null;
    }
}
