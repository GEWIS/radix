<?php

declare(strict_types=1);

namespace App\Tests\Service\Scim;

use App\Exception\Scim\ScimException;
use App\Service\Scim\ScimRetryStrategy;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;

/**
 * The retries the SCIM transport gives a failed push: five, waiting 30 seconds and doubling to a
 * ten-minute cap; a 429 that named a Retry-After is waited out instead of the schedule.
 */
#[CoversClass(ScimRetryStrategy::class)]
final class ScimRetryStrategyTest extends TestCase
{
    private ScimRetryStrategy $strategy;

    protected function setUp(): void
    {
        $this->strategy = new ScimRetryStrategy();
    }

    public function testItRetriesAFailureTheClientMarkedRetryable(): void
    {
        self::assertTrue(
            $this->strategy->isRetryable(
                $this->envelope(0),
                new ScimException(
                    'GET /Users',
                    503,
                    true,
                ),
            ),
        );
    }

    public function testItSendsAFailureTheClientMarkedPermanentToTheFailedTransportAtOnce(): void
    {
        self::assertFalse(
            $this->strategy->isRetryable(
                $this->envelope(0),
                new ScimException(
                    'PUT /Users/1',
                    401,
                    false,
                ),
            ),
        );
    }

    public function testItRetriesAFailureThatIsNotAScimFailure(): void
    {
        self::assertTrue(
            $this->strategy->isRetryable(
                $this->envelope(0),
                new RuntimeException('The database is down'),
            ),
        );
        self::assertTrue(
            $this->strategy->isRetryable(
                $this->envelope(0),
            ),
        );
    }

    public function testItUnwrapsTheHandlerFailureTheWorkerSees(): void
    {
        $retryable = new HandlerFailedException(
            new Envelope(new stdClass()),
            [
                new ScimException(
                    'GET /Users',
                    503,
                    true,
                ),
            ],
        );
        self::assertTrue(
            $this->strategy->isRetryable(
                $this->envelope(0),
                $retryable,
            ),
        );

        $permanent = new HandlerFailedException(
            new Envelope(new stdClass()),
            [
                new ScimException(
                    'PUT /Users/1',
                    401,
                    false,
                ),
            ],
        );
        self::assertFalse(
            $this->strategy->isRetryable(
                $this->envelope(0),
                $permanent,
            ),
        );

        // A handler failure without a SCIM exception underneath stays retryable.
        self::assertTrue(
            $this->strategy->isRetryable(
                $this->envelope(0),
                new HandlerFailedException(
                    new Envelope(new stdClass()),
                    [
                        new RuntimeException('The database is down'),
                    ],
                ),
            ),
        );
    }

    public function testItStopsAfterTheMaximumNumberOfRetries(): void
    {
        $retryable = new ScimException(
            'GET /Users',
            503,
            true,
        );

        self::assertTrue(
            $this->strategy->isRetryable(
                $this->envelope(4),
                $retryable,
            ),
        );
        self::assertFalse(
            $this->strategy->isRetryable(
                $this->envelope(5),
                $retryable,
            ),
        );
    }

    public function testTheWaitingTimeDoublesAndCapsAtTenMinutes(): void
    {
        self::assertSame(
            30_000,
            $this->strategy->getWaitingTime(
                $this->envelope(0),
            ),
        );
        self::assertSame(
            60_000,
            $this->strategy->getWaitingTime(
                $this->envelope(1),
            ),
        );
        self::assertSame(
            120_000,
            $this->strategy->getWaitingTime(
                $this->envelope(2),
            ),
        );
        self::assertSame(
            240_000,
            $this->strategy->getWaitingTime(
                $this->envelope(3),
            ),
        );
        self::assertSame(
            480_000,
            $this->strategy->getWaitingTime(
                $this->envelope(4),
            ),
        );
        // 30s × 2⁵ is 960s; the cap holds it at ten minutes.
        self::assertSame(
            600_000,
            $this->strategy->getWaitingTime(
                $this->envelope(5),
            ),
        );
    }

    public function testTheRetryAfterWinsOverTheScheduleAndIsCapped(): void
    {
        // A Retry-After longer than the schedule is waited out.
        self::assertSame(
            90_000,
            $this->strategy->getWaitingTime(
                $this->envelope(1),
                $this->rateLimited(90_000),
            ),
        );

        // A Retry-After shorter than the schedule does not shorten it.
        self::assertSame(
            30_000,
            $this->strategy->getWaitingTime(
                $this->envelope(0),
                $this->rateLimited(5_000),
            ),
        );

        // An unreasonable Retry-After is capped like the schedule is.
        self::assertSame(
            600_000,
            $this->strategy->getWaitingTime(
                $this->envelope(0),
                $this->rateLimited(3_600_000),
            ),
        );
    }

    private function rateLimited(
        int $retryAfterMs,
    ): ScimException {
        return new ScimException(
            'GET /Users',
            429,
            true,
            'Slow down',
            $retryAfterMs,
        );
    }

    private function envelope(
        int $retryCount,
    ): Envelope {
        return new Envelope(new stdClass())->with(
            new RedeliveryStamp($retryCount),
        );
    }
}
