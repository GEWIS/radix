<?php

declare(strict_types=1);

namespace App\Service\Scim;

use Symfony\Component\Lock\Key;
use Symfony\Component\Lock\LockFactory;

/**
 * Coordinates the administrator's full sync so a second click cannot queue another sweep while
 * one is waiting or running. The lock is held in the shared lock store from dispatch until the
 * handler finishes; its expiry bounds a worker that stopped without clearing it.
 */
final readonly class ScimSyncLock
{
    private const string KEY = 'app.scim.full_sync';
    private const int TTL = 3600;

    public function __construct(
        private LockFactory $lockFactory,
    ) {
    }

    public function acquire(): ?Key
    {
        $key = new Key(self::KEY);
        if (
            !$this->lockFactory->createLockFromKey(
                $key,
                self::TTL,
                false,
            )->acquire()
        ) {
            return null;
        }

        return $key;
    }

    public function release(Key $key): void
    {
        $lock = $this->lockFactory->createLockFromKey(
            $key,
            self::TTL,
            false,
        );
        if (!$lock->isAcquired()) {
            return;
        }

        $lock->release();
    }

    public function isRunning(): bool
    {
        return $this->lockFactory->createLockFromKey(
            new Key(self::KEY),
            self::TTL,
            false,
        )->isAcquired();
    }
}
