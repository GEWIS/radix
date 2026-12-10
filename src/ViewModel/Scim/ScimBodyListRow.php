<?php

declare(strict_types=1);

namespace App\ViewModel\Scim;

use App\Entity\Association\Body;

/**
 * One active body in the groups administration's bodies list, with the number of custom groups
 * it has. Derived groups are not counted.
 */
final readonly class ScimBodyListRow
{
    public function __construct(
        public Body $body,
        public int $customGroupCount,
    ) {
    }
}
