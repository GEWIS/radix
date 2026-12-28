<?php

declare(strict_types=1);

namespace App\Serializer\Api;

use ApiPlatform\State\SerializerContextBuilderInterface;
use App\ApiResource\Association\Member;
use App\State\Api\ApiContractVersion;
use App\State\Api\ApiVersion;
use App\State\Api\ApiVersionRegistry;
use Override;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\DependencyInjection\Attribute\AutowireDecorated;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Serializer\Encoder\JsonEncode;
use Symfony\Component\Serializer\Normalizer\AbstractNormalizer;
use Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;

use function is_string;

#[AsDecorator(decorates: 'api_platform.serializer.context_builder')]
final readonly class ApiSerializerContextBuilder implements SerializerContextBuilderInterface
{
    public function __construct(
        #[AutowireDecorated]
        private SerializerContextBuilderInterface $decorated,
        private MemberSerializationGroups $memberGroups,
        private ApiVersionRegistry $versions,
        private VersionedAttributes $versionedAttributes,
    ) {
    }

    /**
     * @param array<string, mixed>|null $extractedAttributes
     *
     * @return array<string, mixed>
     */
    #[Override]
    public function createFromRequest(
        Request $request,
        bool $normalization,
        ?array $extractedAttributes = null,
    ): array {
        $context = $this->decorated->createFromRequest(
            $request,
            $normalization,
            $extractedAttributes,
        );

        $context[JsonEncode::OPTIONS] = JsonResponse::DEFAULT_ENCODING_OPTIONS;
        $context[AbstractObjectNormalizer::SKIP_NULL_VALUES] = false;

        if (!$normalization) {
            return $context;
        }

        if (Member::class === ($context['resource_class'] ?? null)) {
            $context['groups'] = $this->memberGroups->for(
                $request,
                $context['operation'] ?? null,
            );
        }

        $version = $this->resolvedVersion($request);
        $resourceClass = $context['resource_class'] ?? null;

        if (
            null !== $version
            && is_string($resourceClass)
        ) {
            $attributes = $this->versionedAttributes->forClass(
                $resourceClass,
                $version,
            );

            if (null !== $attributes) {
                $context[AbstractNormalizer::ATTRIBUTES] = $attributes;
            }
        }

        return $context;
    }

    private function resolvedVersion(Request $request): ?ApiContractVersion
    {
        $wire = $request->attributes->get(ApiVersion::RESOLVED_REQUEST_ATTRIBUTE);

        if (!is_string($wire)) {
            return null;
        }

        return $this->versions->findByWire($wire);
    }
}
