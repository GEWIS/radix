<?php

declare(strict_types=1);

namespace App\Controller\User;

use App\Entity\User\Enums\Theme;
use App\Entity\User\Enums\UserRoles;
use App\Entity\User\User;
use App\Repository\User\UserSettingsRepository;
use App\Service\User\UserSettingsService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Saves the theme a signed-in member picked from the navigation menu, and remembers that the terminal theme was
 * unlocked. Served outside `/user/settings` for the same reason as {@see CosmeticsController}: the menu saves with
 * `fetch` from every page, where a sudo confirmation redirect would leave the choice unsaved.
 */
#[IsGranted(
    attribute: UserRoles::User->value,
    message: 'You are not allowed to change these settings.',
)]
#[IsCsrfTokenValid(
    id: 'theme',
    tokenKey: '_csrf_token',
)]
#[Route(
    path: '/user/theme',
    name: 'user_theme',
    methods: ['POST'],
)]
final class ThemeController extends AbstractController
{
    public function __construct(
        private readonly UserSettingsRepository $settingsRepository,
        private readonly UserSettingsService $userSettingsService,
    ) {
    }

    public function __invoke(
        Request $request,
        #[CurrentUser]
        User $user,
    ): Response {
        $theme = Theme::tryFrom($request->request->getString('theme'));
        if (null === $theme) {
            throw new BadRequestHttpException('Unknown theme.');
        }

        $this->userSettingsService->saveTheme(
            $this->settingsRepository->getOrCreateForUser($user),
            $theme,
        );

        return new Response(status: Response::HTTP_NO_CONTENT);
    }
}
