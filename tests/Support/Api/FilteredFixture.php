<?php

declare(strict_types=1);

namespace App\Tests\Support\Api;

use App\State\Api\ApiVersionAvailability;

final readonly class FilteredFixture
{
    public function __construct(
        public int $id,
        #[ApiVersionAvailability(since: 'v5.1.0')]
        public string $introduced,
        #[ApiVersionAvailability(until: 'v5.1.0')]
        public string $removed,
        public FilteredChildFixture $child,
    ) {
    }
}
