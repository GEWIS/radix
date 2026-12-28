<?php

declare(strict_types=1);

namespace App\State\Api;

use Attribute;

/**
 * Names a DTO property differently in older contract versions.
 *
 * The optional path targets a key in the property's inline OpenAPI schema, for example `items.properties.body`
 * to rename the `body` key inside each array item. Without a path the property's own wire name is renamed.
 */
#[Attribute(Attribute::TARGET_PROPERTY | Attribute::IS_REPEATABLE)]
final readonly class ApiVersionName
{
    public function __construct(
        public string $name,
        public ?string $since = null,
        public ?string $until = null,
        public ?string $path = null,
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
