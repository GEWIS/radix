<?php

declare(strict_types=1);

namespace App\Exception\Api;

use App\Exception\User\ApiException;
use PHLAK\SemVer\Version as SemanticVersion;
use Throwable;

use function sprintf;

class VersionRemoved extends ApiException
{
    protected int $httpStatusCode = 406;

    public function __construct(
        SemanticVersion $removedIn,
        SemanticVersion $given,
        int $code = 0,
        ?Throwable $previousThrowable = null,
    ) {
        $message = sprintf(
            'API version must be lower than %s, but %s was given.',
            $removedIn,
            $given,
        );

        parent::__construct(
            $message,
            $code,
            $previousThrowable,
        );
    }
}
