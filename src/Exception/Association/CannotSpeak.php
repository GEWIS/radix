<?php

declare(strict_types=1);

namespace App\Exception\Association;

use DomainException;

/**
 * Only formal members may take part in a meeting's discussion. A graduate attends the meeting as a listener.
 */
final class CannotSpeak extends DomainException
{
}
