<?php

declare(strict_types=1);

namespace App\Tests\Support\Api;

use App\State\Api\ApiVersionAvailability;

final readonly class ChildFixture
{
    public function __construct(
        public int $visible = 0,
        #[ApiVersionAvailability(since: 'v5.1.0')]
        public string $future = '',
    ) {
    }
}
