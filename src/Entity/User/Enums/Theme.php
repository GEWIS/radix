<?php

declare(strict_types=1);

namespace App\Entity\User\Enums;

/**
 * The website themes a member can choose, stored under the same values the document uses for `data-bs-theme`.
 * {@see self::Auto} follows the system colour scheme and the seasonal winter palette. The special themes are unlocked
 * through their own triggers, but their values are the same once unlocked.
 */
enum Theme: string
{
    case Auto = 'auto';
    case Day = 'gewis-day';
    case Night = 'gewis-night';
    case Retro = 'gewis-retro';
    case Terminal = 'gewis-terminal';
    case Cyberpunk = 'gewis-cyberpunk';
    case LaTeX = 'gewis-latex';
    case SudoSos = 'gewis-sudosos';
    case Hubble = 'gewis-hubble';

    /**
     * Whether this theme is one of the hidden themes unlocked through its own trigger.
     */
    public function isSpecial(): bool
    {
        return match ($this) {
            self::Retro, self::Terminal, self::Cyberpunk, self::LaTeX, self::SudoSos, self::Hubble => true,
            self::Auto, self::Day, self::Night => false,
        };
    }
}
