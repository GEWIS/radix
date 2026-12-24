<?php

declare(strict_types=1);

namespace App\Service\Scim;

use Symfony\Component\Lock\LockFactory;

use function array_reverse;
use function array_unique;
use function array_values;
use function sort;

/**
 * Serializes the read-diff-write cycle of one SCIM object across workers. Without it, two
 * consumers can read the same local state, send conflicting PATCH/PUT requests, and flush local
 * hashes that no longer match the remote object. The lock is per object and released after the
 * push; a blocking lock keeps concurrent pushes for the same object queued behind each other.
 */
final readonly class ScimObjectLock
{
    private const float TTL = 900.0;

    public function __construct(
        private LockFactory $lockFactory,
    ) {
    }

    /**
     * @template T
     *
     * @param callable(): T $callback
     *
     * @return T
     */
    public function synchronize(
        string $key,
        callable $callback,
    ): mixed {
        return $this->synchronizeMany(
            [$key],
            $callback,
        );
    }

    /**
     * @template T
     *
     * @param list<string>  $keys
     * @param callable(): T $callback
     *
     * @return T
     */
    public function synchronizeMany(
        array $keys,
        callable $callback,
    ): mixed {
        $keys = array_values(array_unique($keys));
        sort($keys);

        $locks = [];
        try {
            foreach ($keys as $key) {
                $lock = $this->lockFactory->createLock(
                    'app.scim.object.' . $key,
                    self::TTL,
                    true,
                );
                $lock->acquire(true);
                $locks[] = $lock;
            }

            return $callback();
        } finally {
            foreach (array_reverse($locks) as $lock) {
                $lock->release();
            }
        }
    }
}
