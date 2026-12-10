<?php

declare(strict_types=1);

namespace App\Service\Scim;

use App\Exception\Scim\ScimException;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\Retry\RetryStrategyInterface;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Throwable;

use function max;
use function min;

/**
 * The retries the SCIM transport gives a failed push: five, waiting 30 seconds and doubling to
 * a ten-minute cap, because a source that is down needs minutes to come back. A failure the
 * client marks retryable is retried; one it marks permanent goes to the failed transport at
 * once. A 429 that named a Retry-After is waited out instead of the schedule, capped like the
 * schedule is. The nightly reconciliation is the recovery path for what the retries do not
 * cover.
 */
final class ScimRetryStrategy implements RetryStrategyInterface
{
    private const int MAX_RETRIES = 5;
    private const int DELAY_MS = 30_000;
    private const int MULTIPLIER = 2;
    private const int MAX_DELAY_MS = 600_000;

    public function isRetryable(
        Envelope $message,
        ?Throwable $throwable = null,
    ): bool {
        if (
            self::MAX_RETRIES
            <= RedeliveryStamp::getRetryCountFromEnvelope($message)
        ) {
            return false;
        }

        $scim = self::scimExceptionOf($throwable);

        return null === $scim || $scim->retryable;
    }

    public function getWaitingTime(
        Envelope $message,
        ?Throwable $throwable = null,
    ): int {
        $retries = RedeliveryStamp::getRetryCountFromEnvelope($message);
        $delay = self::DELAY_MS * self::MULTIPLIER ** $retries;

        $scim = self::scimExceptionOf($throwable);
        if (
            null !== $scim
            && null !== $scim->retryAfterMs
        ) {
            $delay = max(
                $delay,
                $scim->retryAfterMs,
            );
        }

        return (int) min(
            self::MAX_DELAY_MS,
            $delay,
        );
    }

    /**
     * The SCIM failure underneath a handler failure, when there is one: the handler rethrows
     * it, and the worker sees it wrapped.
     */
    private static function scimExceptionOf(
        ?Throwable $throwable,
    ): ?ScimException {
        if ($throwable instanceof ScimException) {
            return $throwable;
        }

        if ($throwable instanceof HandlerFailedException) {
            foreach ($throwable->getWrappedExceptions() as $wrapped) {
                if ($wrapped instanceof ScimException) {
                    return $wrapped;
                }
            }
        }

        return null;
    }
}
