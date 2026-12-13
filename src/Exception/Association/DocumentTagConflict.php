<?php

declare(strict_types=1);

namespace App\Exception\Association;

use DomainException;

/**
 * A document cannot be open for discussion and marked for decision at the same meeting; the board has to remove the
 * discussion tag first.
 */
final class DocumentTagConflict extends DomainException
{
}
