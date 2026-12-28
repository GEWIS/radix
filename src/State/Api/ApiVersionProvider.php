<?php

declare(strict_types=1);

namespace App\State\Api;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use App\EventListener\Api\VendorAcceptListener;
use App\Service\Api\ApiService;
use Override;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\DependencyInjection\Attribute\AutowireDecorated;
use Symfony\Component\HttpFoundation\Request;

use function is_string;

/**
 * @implements ProviderInterface<object>
 */
#[AsDecorator(
    decorates: 'api_platform.state_provider.read',
    priority: 20,
)]
final readonly class ApiVersionProvider implements ProviderInterface
{
    /**
     * @param ProviderInterface<object> $decorated
     */
    public function __construct(
        #[AutowireDecorated]
        private ProviderInterface $decorated,
        private ApiService $apiService,
        private ApiVersionRegistry $versions,
    ) {
    }

    /**
     * @param array<string, mixed> $uriVariables
     * @param array<string, mixed> $context
     */
    #[Override]
    public function provide(
        Operation $operation,
        array $uriVariables = [],
        array $context = [],
    ): object|array|null {
        $extra = $operation->getExtraProperties();
        $since = $extra[ApiVersion::SINCE] ?? null;
        $until = $extra[ApiVersion::UNTIL] ?? null;

        if (
            is_string($since)
            || is_string($until)
        ) {
            $version = $this->versions->assertOperationAvailable(
                is_string($since) ? $since : null,
                is_string($until) ? $until : null,
                $this->apiService->parseVersion(
                    $this->negotiated($context),
                ),
            );

            $request = $context['request'] ?? null;

            if ($request instanceof Request) {
                $request->attributes->set(
                    ApiVersion::RESOLVED_REQUEST_ATTRIBUTE,
                    $version->wire,
                );
            }
        } else {
            $this->resolveOptionalVersion($context);
        }

        return $this->decorated->provide(
            $operation,
            $uriVariables,
            $context,
        );
    }

    /**
     * An unversioned endpoint stays callable without a version, but a consumer that sends a supported version gets
     * that contract's shape. Older versions and malformed values are ignored rather than refused.
     *
     * @param array<string, mixed> $context
     */
    private function resolveOptionalVersion(array $context): void
    {
        $request = $context['request'] ?? null;

        if (!($request instanceof Request)) {
            return;
        }

        $negotiated = $this->negotiated($context);

        if (null === $negotiated) {
            return;
        }

        $given = $this->apiService->tryParseVersion($negotiated);

        if (null === $given) {
            return;
        }

        $version = $this->versions->find($given);

        if (null === $version) {
            return;
        }

        $request->attributes->set(
            ApiVersion::RESOLVED_REQUEST_ATTRIBUTE,
            $version->wire,
        );
    }

    /**
     * @param array<string, mixed> $context
     */
    private function negotiated(array $context): ?string
    {
        $request = $context['request'] ?? null;

        if (!($request instanceof Request)) {
            return null;
        }

        $accept = $request->attributes->get(VendorAcceptListener::NEGOTIATED_VERSION);

        return is_string($accept)
            ? $accept
            : null;
    }
}
