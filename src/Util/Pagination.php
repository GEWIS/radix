<?php

declare(strict_types=1);

namespace App\Util;

use function ceil;
use function in_array;
use function max;

/**
 * The pagination of plain (non-live-component) pages: the offered sizes, the query parameters, and the window maths.
 * The paginated overview components carry their own copy of the sizes in PageSizeTrait, because there the size is a
 * live prop; a page takes it from the query string.
 */
final class Pagination
{
    public const array PAGE_SIZES = [
        10,
        25,
        50,
        100,
    ];

    public const int DEFAULT_PAGE_SIZE = 25;

    public static function page(int $requested): int
    {
        return max(
            1,
            $requested,
        );
    }

    public static function pageSize(int $requested): int
    {
        return in_array(
            $requested,
            self::PAGE_SIZES,
            true,
        )
            ? $requested
            : self::DEFAULT_PAGE_SIZE;
    }

    public static function totalPages(
        int $total,
        int $pageSize,
    ): int {
        return max(
            1,
            (int) ceil($total / $pageSize),
        );
    }
}
