<?php

declare(strict_types=1);

namespace App\Tests\Entity\User;

use App\Entity\User\Enums\Theme;
use App\Entity\User\User;
use App\Entity\User\UserSettings;
use PHPUnit\Framework\TestCase;

/**
 * The GDPR export must expose every stored preference, so a new setting cannot be added without also exporting it to
 * the member. This pins the exported shape and values.
 */
final class UserSettingsTest extends TestCase
{
    public function testGdprArrayExportsEverySetting(): void
    {
        $settings = new UserSettings(self::createStub(User::class));
        $settings->photoTaggingOptOut = true;
        $settings->hideYearOfBirth = true;
        $settings->theme = Theme::Retro;
        $settings->unlockTheme(Theme::Retro);

        self::assertSame(
            [
                'disableCosmetics' => false,
                'colourVision' => 'default',
                'photoTaggingOptOut' => true,
                'photoVisibility' => 'selected',
                'hideYearOfBirth' => true,
                'hideBirthdayOnFrontpage' => false,
                'notificationsPaused' => false,
                'theme' => 'gewis-retro',
                'unlockedThemes' => ['gewis-retro'],
            ],
            $settings->toGdprArray(),
        );
    }

    public function testUnlockingASpecialThemeAddsOnlyThatThemeAndOnlyOnce(): void
    {
        $settings = new UserSettings(self::createStub(User::class));

        $settings->unlockTheme(Theme::Retro);
        $settings->unlockTheme(Theme::Day);
        $settings->unlockTheme(Theme::Retro);
        $settings->unlockTheme(Theme::Terminal);

        self::assertSame(
            [
                'gewis-retro',
                'gewis-terminal',
            ],
            $settings->getUnlockedThemeValues(),
        );
        self::assertTrue($settings->hasUnlockedTheme(Theme::Retro));
        self::assertTrue($settings->hasUnlockedTheme(Theme::Terminal));
        self::assertFalse($settings->hasUnlockedTheme(Theme::Cyberpunk));
    }
}
