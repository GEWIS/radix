<?php

declare(strict_types=1);

namespace App\Tests\Security\User;

use App\Tests\Support\BuildsSudoMode;
use PHPUnit\Framework\Attributes\DoesNotPerformAssertions;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

use function time;

/**
 * The edges of a grant: what an expired one does and what a value that is not a grant does.
 */
final class SudoModeBranchesTest extends TestCase
{
    use BuildsSudoMode;

    public function testAnExpiredGrantIsNotRevived(): void
    {
        $clock = new MockClock();
        $sudo = $this->sudoMode(
            $this->session(),
            $this->tokenStorage('8025'),
            clock: $clock,
        );
        $sudo->grant();

        $clock->modify('+' . (self::TTL_SECONDS + 1) . ' seconds');
        $sudo->touch();

        self::assertFalse($sudo->isActive());
    }

    public function testTheRemainingTimeCountsDown(): void
    {
        $clock = new MockClock();
        $sudo = $this->sudoMode(
            $this->session(),
            $this->tokenStorage('8025'),
            clock: $clock,
        );
        $sudo->grant();

        $clock->modify('+100 seconds');

        self::assertSame(
            self::TTL_SECONDS - 100,
            $sudo->remainingSeconds(),
        );
    }

    public function testAValueThatIsNotAGrantIsNoGrant(): void
    {
        $session = $this->session();
        $tokenStorage = $this->tokenStorage('8025');
        $valkey = $this->valkey();

        $valkey->setex(
            $this->key($session),
            100,
            'not a grant',
        );

        self::assertSame(
            0,
            $this->sudoMode(
                $session,
                $tokenStorage,
                valkey: $valkey,
            )->remainingSeconds(),
        );
    }

    public function testAGrantWrittenForAnotherAccountIsNoGrant(): void
    {
        $session = $this->session();
        $tokenStorage = $this->tokenStorage('8025');
        $valkey = $this->valkey();

        $now = time();
        $valkey->setex(
            $this->key($session),
            100,
            $now . ':8001',
        );

        self::assertSame(
            0,
            $this->sudoMode(
                $session,
                $tokenStorage,
                valkey: $valkey,
            )->remainingSeconds(),
        );
    }

    public function testAGrantWhoseTimestampsAreNotNumbersIsNoGrant(): void
    {
        $session = $this->session();
        $tokenStorage = $this->tokenStorage('8025');
        $valkey = $this->valkey();

        $valkey->setex(
            $this->key($session),
            100,
            'now:8025',
        );

        self::assertSame(
            0,
            $this->sudoMode(
                $session,
                $tokenStorage,
                valkey: $valkey,
            )->remainingSeconds(),
        );
    }

    #[DoesNotPerformAssertions]
    public function testRevokingWithoutAKeyDoesNothing(): void
    {
        $this->sudoMode(
            $this->session(''),
            $this->tokenStorage('8025'),
        )->revoke();
    }

    private function key(SessionInterface $session): string
    {
        return 'gws_sudo_main_' . $session->getId();
    }
}
