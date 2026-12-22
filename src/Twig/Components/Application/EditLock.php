<?php

declare(strict_types=1);

namespace App\Twig\Components\Application;

use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;

/**
 * Wraps an edit form so concurrent edits are detected: the controller pings while the form is open and releases
 * the lock on page unload, so the next editor sees {@see EditLockNotice} instead of overwriting silently. The
 * lost-lock message belongs to the mechanism, not to any one page, and is not a parameter.
 */
#[AsTwigComponent(
    name: 'Application:EditLock',
    template: 'components/Application/EditLock.html.twig',
)]
final class EditLock
{
    public string $pingUrl;

    public string $releaseUrl;

    public string $csrfToken;
}
