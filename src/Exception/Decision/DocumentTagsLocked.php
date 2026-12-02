<?php

declare(strict_types=1);

namespace App\Exception\Decision;

use DomainException;

/**
 * The meeting has already taken place, so the tags recording what members were asked to do with the document
 * can no longer change.
 */
final class DocumentTagsLocked extends DomainException
{
}
