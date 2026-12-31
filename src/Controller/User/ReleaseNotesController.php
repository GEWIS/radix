<?php

declare(strict_types=1);

namespace App\Controller\User;

use App\Entity\User\Enums\UserRoles;
use App\Entity\User\User;
use App\Service\Application\ReleaseNotes\ReleaseNotesService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted(
    attribute: UserRoles::User->value,
    message: 'You are not allowed to view release notes.',
)]
#[Route(
    path: '/whats-new',
    name: 'user_release_notes_',
)]
final class ReleaseNotesController extends AbstractController
{
    public function __construct(
        private readonly ReleaseNotesService $releaseNotes,
    ) {
    }

    #[Route(
        path: '',
        name: 'index',
        methods: ['GET'],
    )]
    public function index(
        #[CurrentUser]
        User $user,
    ): Response {
        return $this->render(
            'user/release-notes/index.html.twig',
            [
                'hasUnseen' => [] !== $this->releaseNotes->unseenReleases($user),
            ],
        );
    }

    #[IsCsrfTokenValid(
        id: 'release_notes_seen',
        tokenKey: '_csrf_token',
    )]
    #[Route(
        path: '/seen',
        name: 'seen',
        methods: ['POST'],
    )]
    public function markSeen(
        #[CurrentUser]
        User $user,
    ): Response {
        $this->releaseNotes->markSeen($user);

        return new Response(status: Response::HTTP_NO_CONTENT);
    }
}
