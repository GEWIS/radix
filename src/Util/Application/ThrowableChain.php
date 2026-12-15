<?php

declare(strict_types=1);

namespace App\Util\Application;

use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Throwable;

/**
 * Finds an exception type inside the exception chain: kernel.exception can deliver a wrapper around the original
 * exception, so a listener for one specific type has to look through the chain rather than at the outermost
 * exception.
 */
final class ThrowableChain
{
    /**
     * The first {@see AccessDeniedException} in the chain, or null when there is none.
     */
    public static function findAccessDenied(?Throwable $throwable): ?AccessDeniedException
    {
        while (null !== $throwable) {
            if ($throwable instanceof AccessDeniedException) {
                return $throwable;
            }

            $throwable = $throwable->getPrevious();
        }

        return null;
    }
}
