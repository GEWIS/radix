<?php

declare(strict_types=1);

namespace App\Tests\Integration\Controller\User;

use App\Controller\User\ThemeController;
use App\Entity\User\Enums\Theme;
use App\Entity\User\Enums\UserRoles;
use App\Entity\User\User;
use App\Entity\User\UserSettings;
use App\Repository\User\UserSettingsRepository;
use App\Tests\Integration\DatabaseTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * The navbar theme buttons post here, so the action returns no page and stores the preference. Invoked directly, as
 * the rest of the suite does; the class-level ROLE_USER and CSRF guards are enforced at the HTTP layer.
 */
final class ThemeControllerTest extends DatabaseTestCase
{
    private const int MEMBER = 8030;

    /**
     * @return iterable<string, array{Theme}>
     */
    public static function regularThemes(): iterable
    {
        yield 'day' => [Theme::Day];
        yield 'night' => [Theme::Night];
        yield 'auto' => [Theme::Auto];
    }

    #[DataProvider('regularThemes')]
    public function testChoosingARegularThemeStoresItAndAnswersWithoutContent(Theme $theme): void
    {
        $user = $this->authenticate();

        $response = self::getContainer()->get(ThemeController::class)(
            $this->request(['theme' => $theme->value]),
            $user,
        );

        self::assertSame(
            Response::HTTP_NO_CONTENT,
            $response->getStatusCode(),
        );
        $settings = $this->settings();
        self::assertSame(
            $theme,
            $settings->theme,
        );
        self::assertSame(
            [],
            $settings->getUnlockedThemeValues(),
        );
    }

    /**
     * @return iterable<string, array{Theme}>
     */
    public static function specialThemes(): iterable
    {
        yield 'retro PC' => [Theme::Retro];
        yield 'cyberpunk' => [Theme::Cyberpunk];
        yield 'terminal' => [Theme::Terminal];
        yield 'LaTeX' => [Theme::LaTeX];
        yield 'SudoSOS' => [Theme::SudoSos];
        yield 'Hubble' => [Theme::Hubble];
    }

    #[DataProvider('specialThemes')]
    public function testChoosingASpecialThemeRemembersTheUnlockAndKeepsItAfterAnotherChoice(Theme $theme): void
    {
        $user = $this->authenticate();
        $controller = self::getContainer()->get(ThemeController::class);

        $controller(
            $this->request(['theme' => $theme->value]),
            $user,
        );
        $settings = $this->settings();
        self::assertSame(
            $theme,
            $settings->theme,
        );
        self::assertSame(
            [$theme->value],
            $settings->getUnlockedThemeValues(),
        );

        $controller(
            $this->request(['theme' => Theme::Day->value]),
            $user,
        );
        self::assertSame(
            Theme::Day,
            $settings->theme,
        );
        self::assertSame(
            [$theme->value],
            $settings->getUnlockedThemeValues(),
        );
    }

    public function testUnlockingOneSpecialThemeDoesNotUnlockTheOthers(): void
    {
        $user = $this->authenticate();
        $controller = self::getContainer()->get(ThemeController::class);

        $controller(
            $this->request(['theme' => Theme::Retro->value]),
            $user,
        );
        $controller(
            $this->request(['theme' => Theme::Cyberpunk->value]),
            $user,
        );

        $settings = $this->settings();
        self::assertSame(
            [
                'gewis-retro',
                'gewis-cyberpunk',
            ],
            $settings->getUnlockedThemeValues(),
        );
        self::assertTrue($settings->hasUnlockedTheme(Theme::Retro));
        self::assertTrue($settings->hasUnlockedTheme(Theme::Cyberpunk));
        self::assertFalse($settings->hasUnlockedTheme(Theme::Terminal));
        self::assertFalse($settings->hasUnlockedTheme(Theme::LaTeX));
        self::assertFalse($settings->hasUnlockedTheme(Theme::SudoSos));
        self::assertFalse($settings->hasUnlockedTheme(Theme::Hubble));
    }

    public function testAnUnknownThemeIsRejected(): void
    {
        $user = $this->authenticate();

        $this->expectException(BadRequestHttpException::class);

        self::getContainer()->get(ThemeController::class)(
            $this->request(['theme' => 'not-a-theme']),
            $user,
        );
    }

    private function settings(): UserSettings
    {
        $settings = self::getContainer()->get(UserSettingsRepository::class)->find(self::MEMBER);
        self::assertInstanceOf(
            UserSettings::class,
            $settings,
        );

        return $settings;
    }

    /**
     * @param array<string, mixed> $body
     */
    private function request(array $body): Request
    {
        $session = self::getContainer()->get('session.factory')->createSession();
        self::assertInstanceOf(
            FlashBagAwareSessionInterface::class,
            $session,
        );

        $request = Request::create(
            '/en/user/theme',
            'POST',
            $body,
        );
        $request->setSession($session);
        self::getContainer()->get('request_stack')->push($request);

        return $request;
    }

    private function authenticate(): User
    {
        $user = $this->entityManager->getRepository(User::class)->find(self::MEMBER);
        self::assertInstanceOf(
            User::class,
            $user,
        );

        self::getContainer()->get('security.token_storage')->setToken(new UsernamePasswordToken(
            $user,
            'main',
            [UserRoles::User->value],
        ));

        return $user;
    }
}
