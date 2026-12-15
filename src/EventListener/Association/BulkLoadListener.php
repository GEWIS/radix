<?php

declare(strict_types=1);

namespace App\EventListener\Association;

use App\Service\Association\ProjectionState;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

use function in_array;

/**
 * Keeps the projection out of the way while the register is being filled in bulk.
 *
 * `RegisterUpdateListener` projects a decision the moment it is persisted, which is right for the application, where
 * a decision is recorded on its own. Loading fixtures persists a whole register in one flush, and the order Doctrine
 * chooses within that flush is not guaranteed: a decision can reach the projection before the subdecisions it is
 * assembled from, and what gets written is a decision with no content.
 *
 * Nothing is lost by disabling it: `app:decision:generate` rebuilds the projection from the finished register, and
 * `make seed` runs it immediately after the fixtures for exactly that reason.
 */
#[AsEventListener(event: ConsoleEvents::COMMAND)]
final class BulkLoadListener
{
    private const array BULK_COMMANDS = [
        'app:fixtures:load',
        'doctrine:fixtures:load',
    ];

    public function __construct(private readonly ProjectionState $state)
    {
    }

    public function __invoke(ConsoleCommandEvent $event): void
    {
        if (
            !in_array(
                $event->getCommand()?->getName(),
                self::BULK_COMMANDS,
                true,
            )
        ) {
            return;
        }

        $this->state->disable();
    }
}
