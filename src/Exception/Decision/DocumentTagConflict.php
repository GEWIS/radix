<?php

declare(strict_types=1);

namespace App\Exception\Decision;

use DomainException;

/**
 * A document cannot be open for discussion and up for decision at the same meeting; the board has to close the
 * discussion first.
 */
final class DocumentTagConflict extends DomainException
{
}
