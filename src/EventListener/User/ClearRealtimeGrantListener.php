<?php

declare(strict_types=1);

namespace App\EventListener\User;

use App\Service\Application\RealtimeAuthorization;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Security\Http\Event\LogoutEvent;

/**
 * The hub validates the subscribe cookie by itself and is not notified when a session ends, so a browser keeps
 * receiving the account's messages until the cookie expires.
 */
#[AsEventListener(
    event: LogoutEvent::class,
    dispatcher: 'security.event_dispatcher.main',
)]
final class ClearRealtimeGrantListener
{
    public function __construct(private readonly RealtimeAuthorization $realtime)
    {
    }

    public function __invoke(LogoutEvent $event): void
    {
        $this->realtime->revoke();
    }
}
