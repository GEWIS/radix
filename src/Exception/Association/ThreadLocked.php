<?php

declare(strict_types=1);

namespace App\Exception\Association;

use DomainException;

/**
 * The board locked this discussion thread, so no reply or reaction can be added to it.
 */
final class ThreadLocked extends DomainException
{
}
