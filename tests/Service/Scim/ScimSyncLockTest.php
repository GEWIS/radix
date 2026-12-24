<?php

declare(strict_types=1);

namespace App\Tests\Service\Scim;

use App\Service\Scim\ScimSyncLock;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Lock\Key;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

use function serialize;
use function unserialize;

final class ScimSyncLockTest extends TestCase
{
    public function testItReportsAQueuedRunAndReleasesTheLock(): void
    {
        $lock = new ScimSyncLock(
            new LockFactory(new InMemoryStore()),
        );

        self::assertFalse($lock->isRunning());

        $key = $lock->acquire();
        self::assertNotNull($key);
        self::assertTrue($lock->isRunning());
        self::assertNull($lock->acquire());

        $restored = unserialize(serialize($key));
        self::assertInstanceOf(
            Key::class,
            $restored,
        );
        $lock->refresh($restored);
        $lock->release($restored);

        self::assertFalse($lock->isRunning());
    }
}
