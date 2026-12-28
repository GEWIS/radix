<?php

declare(strict_types=1);

namespace App\State\Api;

use Attribute;

#[Attribute(Attribute::TARGET_PROPERTY)]
final readonly class ApiVersionAvailability
{
    public function __construct(
        public ?string $since = null,
        public ?string $until = null,
    ) {
    }

    public function permits(ApiContractVersion $version): bool
    {
        return $version->permits(
            $this->since,
            $this->until,
        );
    }
}
