<?php

declare(strict_types=1);

namespace App\Entity\Application\Enums;

use Locale as IntlLocale;
use Override;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\Translation\TranslatableInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

use function array_map;
use function array_merge;

/**
 * The languages the website supports.
 *
 * These are directly related to the contents of decisions in the register: a change here has to be made there too.
 *
 * LangParam is the format compatible with $translator->translate(locale: $langparam).
 * Locale should be compatible with dates.
 *
 * @phpstan-type LangParam = 'en'|'nl'
 * @phpstan-type Locale = 'en_GB'|'nl_NL'
 */
enum Languages: string implements TranslatableInterface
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
    public static function fromLangParam(string $langParam): Languages
    {
        return match ($langParam) {
            'en' => self::English,
            'nl' => self::Dutch,
        };
    }

    /**
     * The language of the current request, derived from the active locale. The intl locale is a plain string, so the
     * narrowing to a supported language happens here, once, instead of at every call site.
     */
    public static function current(): Languages
    {
        // The intl locale is a plain string, so match it here rather than coerce it into the strict fromLangParam():
        // fall back to English for anything but Dutch.
        return match (IntlLocale::getDefault()) {
            'nl', 'nl_NL' => self::Dutch,
            default => self::English,
        };
    }

    public function label(): TranslatableMessage
    {
        return match ($this) {
            self::English => new TranslatableMessage('English'),
            self::Dutch => new TranslatableMessage('Dutch'),
        };
    }

    #[Override]
    public function trans(
        TranslatorInterface $translator,
        ?string $locale = null,
    ): string {
        return $this->label()->trans(
            $translator,
            $locale,
        );
    }

    /**
     * @return array<array-key, Languages|string>
     */
    public static function values(): array
    {
        return array_merge(
            array_map(
                static fn (self $language) => $language->getLangParam(),
                self::cases(),
            ),
            self::cases(),
        );
    }

    /**
     * @return string[]
     */
    public static function stringValues(): array
    {
        return array_map(
            static fn (self $language) => $language->getLangParam(),
            self::cases(),
        );
    }
}
