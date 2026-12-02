<?php

declare(strict_types=1);

namespace App\Exception\Decision;

use DomainException;

/**
 * The meeting has already taken place, so the tags that recorded what it asked of a document can no longer change.
 */
final class DocumentTagsLocked extends DomainException
{
}
