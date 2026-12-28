<?php

declare(strict_types=1);

namespace App\State\Api;

use Symfony\Component\HttpFoundation\Request;

use function is_string;

final readonly class ApiVersionResolver
{
    public function __construct(private ApiVersionRegistry $versions)
    {
    }

    public function fromRequest(?Request $request): ?ApiContractVersion
    {
        $wire = $request?->attributes->get(ApiVersion::RESOLVED_REQUEST_ATTRIBUTE);

        if (!is_string($wire)) {
            return null;
        }

        return $this->versions->findByWire($wire);
    }

    public function resolvedOrCurrent(?Request $request): ApiContractVersion
    {
        return $this->fromRequest($request) ?? $this->versions->current();
    }
}
