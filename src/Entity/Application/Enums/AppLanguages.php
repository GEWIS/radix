<?php

declare(strict_types=1);

namespace App\Entity\Application\Enums;

use function explode;

/**
 * The translations that decisions are recorded in.
 *
 * LangParam is the format compatible with $translator->translate(locale: $langparam).
 * Locale is the format used for dates.
 *
 * @psalm-type LangParam = 'en'|'nl'
 * @psalm-type Locale = 'en_GB'|'nl_NL'
 */
enum AppLanguages: string
{
    case English = 'english_greatbritain';
    case Dutch = 'dutch_netherlands';

    /**
     * An explode loses the literal return type, hence the match.
     *
     * @return LangParam
     */
    public function getLangParam(): string
    {
        return match ($this) {
            self::English => 'en',
            self::Dutch => 'nl',
        };
    }

    /**
     * @return Locale
     */
    public function getLocale(): string
    {
        return match ($this) {
            self::English => 'en_GB',
            self::Dutch => 'nl_NL',
        };
    }

    /**
     * @param LangParam $langParam
     */
    public static function fromLangParam(string $langParam): AppLanguages
    {
        return match ($langParam) {
            'en' => self::English,
            'nl' => self::Dutch,
        };
    }

    /**
     * @param Locale $locale
     */
    public static function fromLocale(string $locale): AppLanguages
    {
        return self::fromLangParam(explode('_', $locale)[0]);
    }
}
