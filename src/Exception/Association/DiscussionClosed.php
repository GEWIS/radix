<?php

declare(strict_types=1);

namespace App\Exception\Association;

use DomainException;

/**
 * The document is not open for discussion, or its deadline has passed, so no new comment or reaction can be added.
 */
final class DiscussionClosed extends DomainException
{
}
