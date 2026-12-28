<?php

declare(strict_types=1);

namespace App\Tests\Support\Api;

final readonly class NestedFixture
{
    public function __construct(
        public int $id,
        public ChildFixture $child,
    ) {
    }
}
