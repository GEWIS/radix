<?php

declare(strict_types=1);

namespace App\MessageHandler\Scim;

use App\Message\Scim\SyncAllMessage;
use App\Service\Scim\ScimRetryStrategy;
use App\Service\Scim\ScimSyncCoordinator;
use App\Service\Scim\ScimSyncLock;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Envelope;
use Throwable;

use function time;

/**
 * Runs the sweep queued by the administration's full-sync button. The run lock is kept through
 * Messenger retries, refreshed during a long sweep, and released only when the message succeeds
 * or will not be retried again.
 */
#[AsMessageHandler]
final readonly class SyncAllHandler
{
    private const int REFRESH_INTERVAL = 60;

    public function __construct(
        private ScimSyncCoordinator $coordinator,
        private ScimSyncLock $syncLock,
        private ScimRetryStrategy $retryStrategy,
    ) {
    }

    public function __invoke(
        SyncAllMessage $message,
        Envelope $envelope,
    ): void {
        $lockKey = $message->lockKey();
        if (null !== $lockKey) {
            $this->syncLock->refresh($lockKey);
        }

        $lastRefresh = time();
        $onProgress = null === $lockKey
            ? null
            : function () use ($lockKey, &$lastRefresh): void {
                $now = time();
                if ($now - $lastRefresh < self::REFRESH_INTERVAL) {
                    return;
                }

                $lastRefresh = $now;
                $this->syncLock->refresh($lockKey);
            };

        try {
            $this->coordinator->sweep(
                $message->isFullRepair(),
                false,
                $onProgress,
            );
        } catch (Throwable $exception) {
            if (
                null !== $lockKey
                && !$this->retryStrategy->isRetryable(
                    $envelope,
                    $exception,
                )
            ) {
                $this->syncLock->release($lockKey);
            }

            throw $exception;
        }

        if (null === $lockKey) {
            return;
        }

        $this->syncLock->release($lockKey);
    }
}
