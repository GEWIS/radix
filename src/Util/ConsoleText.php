<?php

declare(strict_types=1);

namespace App\Util;

use function preg_replace;

/**
 * Escapes untrusted remote text before writing it to a console line.
 */
final class ConsoleText
{
    public static function printable(string $value): string
    {
        return preg_replace(
            '/[^\x20-\x7E]/',
            '?',
            $value,
        ) ?? '';
    }
}
