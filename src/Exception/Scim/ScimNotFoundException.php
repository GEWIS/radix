<?php

declare(strict_types=1);

namespace App\Exception\Scim;

/**
 * The remote object does not exist (404). Not retryable: repeating the request against a
 * missing object cannot succeed, and the caller decides what to do (a delete treats it as a
 * no-op, an update becomes a create).
 */
class ScimNotFoundException extends ScimException
{
    public function __construct(
        string $endpoint,
        ?string $detail = null,
    ) {
        parent::__construct(
            $endpoint,
            404,
            false,
            $detail,
        );
    }
}
