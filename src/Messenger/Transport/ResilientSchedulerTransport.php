<?php

declare(strict_types=1);

namespace App\Messenger\Transport;

use Override;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\Transport\TransportInterface;

use function func_get_args;

/**
 * The schedule reads its checkpoint from Valkey, so an outage there has to be survived the same way as a broker
 * outage: yield nothing and retry in the same process. `SchedulerTransport` implements `TransportInterface` and
 * nothing else.
 */
final readonly class ResilientSchedulerTransport implements TransportInterface
{
    public function __construct(
        private TransportInterface $decorated,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * {@inheritDoc}
     *
     * @return iterable<Envelope>
     */
    #[Override]
    public function get(int $fetchSize = 1): iterable
    {
        // Forwarded positionally because the decorated transport may not declare the interface's fetch-size argument.
        $arguments = func_get_args();

        return $this->survivingReceiveFailure(
            $this->logger,
            fn (): iterable => $this->decorated->get(...$arguments),
        );
    }

    #[Override]
    public function ack(Envelope $envelope): void
    {
        $this->decorated->ack($envelope);
    }

    #[Override]
    public function reject(Envelope $envelope): void
    {
        $this->decorated->reject($envelope);
    }

    #[Override]
    public function send(Envelope $envelope): Envelope
    {
        return $this->decorated->send($envelope);
    }

    /**
     * `Worker::run()` iterates the receiver outside any try/catch, so a broker that stops responding ends the process
     * with a restart loop. Yielding nothing instead means the worker retries after its `--sleep` interval, in the
     * same process.
     *
     * Only receiving is caught. An `ack()` that fails has to stay an error: swallowing it would treat the message
     * as handled although the broker will deliver it again.
     *
     * @param callable(): iterable<Envelope> $receive
     *
     * @return iterable<Envelope>
     */
    private function survivingReceiveFailure(
        LoggerInterface $logger,
        callable $receive,
    ): iterable {
        try {
            yield from $receive();
        } catch (TransportException $e) {
            $logger->error(
                'Could not receive from the transport, waiting rather than stopping the worker.',
                ['exception' => $e],
            );
        }
    }
}
