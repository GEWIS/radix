<?php

declare(strict_types=1);

namespace App\EventListener\Application;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ResponseEvent;

/**
 * Asks the browser to send the client hints that identify the user's device.
 *
 * The low-entropy hints (the browser brand, whether it is mobile, the platform) arrive unasked; these are the ones that
 * have to be requested. They distinguish Windows 11 from Windows 10, since the user agent is `Windows NT 10.0` for
 * both and always will be.
 *
 * Only browsers that implement client hints send them, and only over a secure context, so nothing here is guaranteed to
 * come back. The user agent stays the fallback.
 */
#[AsEventListener(event: ResponseEvent::class)]
final readonly class ClientHintsListener
{
    private const string ACCEPTED = 'Sec-CH-UA-Platform-Version, Sec-CH-UA-Full-Version-List, Sec-CH-UA-Model, '
        . 'Sec-CH-UA-Arch, Sec-CH-UA-Bitness';

    public function __invoke(ResponseEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $event->getResponse()->headers->set(
            'Accept-CH',
            self::ACCEPTED,
        );
    }
}
