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

    /**
     * Probes the lock by trying to take it and releasing it again. A fresh Key cannot use
     * Lock::isAcquired() with RedisStore: existence depends on the token stored in the acquired
     * Key, which a fresh Key does not carry.
     */
    public function isRunning(): bool
    {
        $lock = $this->lockFactory->createLock(
            self::KEY,
            self::TTL,
            false,
        );
        if ($lock->acquire()) {
            $lock->release();

            return false;
        }

        return true;
    }

    public function refresh(Key $key): void
    {
        $lock = $this->lockFactory->createLockFromKey(
            $key,
            self::TTL,
            false,
        );
        if (!$lock->isAcquired()) {
            return;
        }

        $lock->refresh();
    }
}
