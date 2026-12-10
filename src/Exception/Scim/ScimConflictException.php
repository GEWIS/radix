<?php

declare(strict_types=1);

namespace App\Exception\Scim;

/**
 * A create matched an object the SCIM source already manages (409). Not retryable: adopting
 * the existing object resolves the conflict.
 */
class ScimConflictException extends ScimException
{
    public function __construct(
        string $endpoint,
        ?string $detail = null,
    ) {
        parent::__construct(
            $endpoint,
            409,
            false,
            $detail,
        );
    }
}
