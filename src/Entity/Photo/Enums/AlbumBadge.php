<?php

declare(strict_types=1);

namespace App\Entity\Photo\Enums;

/**
 * The badge shown on an album card: `New` for an album created within the last week, `Updated` for an album with a
 * published descendant created in that window.
 */
enum AlbumBadge: string
{
    case New = 'new';
    case Updated = 'updated';
}
