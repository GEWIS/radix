<?php

declare(strict_types=1);

namespace App\Serializer\Api;

use App\State\Api\ApiContractVersion;
use App\State\Api\ApiVersion;
use App\State\Api\ApiVersionName;
use App\State\Api\ApiVersionRegistry;
use Override;
use ReflectionProperty;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\DependencyInjection\Attribute\AutowireDecorated;
use Symfony\Component\Serializer\NameConverter\NameConverterInterface;

use function class_exists;
use function is_string;
use function property_exists;

#[AsDecorator(decorates: 'api_platform.name_converter.metadata_aware')]
final readonly class VersionedNameConverter implements NameConverterInterface
{
    public function __construct(
        #[AutowireDecorated]
        private NameConverterInterface $decorated,
        private ApiVersionRegistry $versions,
    ) {
    }

    /**
     * @param class-string|null    $class
     * @param array<string, mixed> $context
     */
    #[Override]
    public function normalize(
        string $propertyName,
        ?string $class = null,
        ?string $format = null,
        array $context = [],
    ): string {
        $version = $this->version($context);

        if (
            null !== $version
            && null !== $class
            && class_exists($class)
            && property_exists(
                $class,
                $propertyName,
            )
        ) {
            $property = new ReflectionProperty(
                $class,
                $propertyName,
            );

            foreach ($property->getAttributes(ApiVersionName::class) as $attribute) {
                $name = $attribute->newInstance();

                if (
                    null === $name->path
                    && $name->permits($version)
                ) {
                    return $name->name;
                }
            }
        }

        return $this->decorated->normalize(
            $propertyName,
            $class,
            $format,
            $context,
        );
    }

    /**
     * @param class-string|null    $class
     * @param array<string, mixed> $context
     */
    #[Override]
    public function denormalize(
        string $propertyName,
        ?string $class = null,
        ?string $format = null,
        array $context = [],
    ): string {
        return $this->decorated->denormalize(
            $propertyName,
            $class,
            $format,
            $context,
        );
    }

    /**
     * @param array<string, mixed> $context
     */
    private function version(array $context): ?ApiContractVersion
    {
        $wire = $context[ApiVersion::SERIALIZER_VERSION_CONTEXT] ?? null;

        if (!is_string($wire)) {
            return null;
        }

        return $this->versions->findByWire($wire);
    }
}
