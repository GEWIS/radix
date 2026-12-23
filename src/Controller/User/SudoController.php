<?php

declare(strict_types=1);

namespace App\Controller\User;

use App\Entity\Application\Enums\AlertTypes;
use App\Security\User\OidcReAuthenticationStarter;
use App\Security\User\SudoMode;
use App\Security\User\SudoReAuthenticationEntryPoint;
use App\Security\User\SudoReplay;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

use function is_array;
use function is_string;
use function str_starts_with;

#[Route(
    path: '/user/sudo',
    name: 'user_sudo_',
)]
final class SudoController extends AbstractController
{
    public function __construct(
        private readonly SudoReplay $replay,
        private readonly OidcReAuthenticationStarter $starter,
        private readonly SudoMode $sudoMode,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    #[Route(
        path: '/reauth',
        name: 'reauth',
        methods: ['GET'],
    )]
    public function reauth(
        Request $request,
        TokenStorageInterface $tokenStorage,
    ): Response {
        $session = $request->getSession();
        $pending = $session->get(SudoReAuthenticationEntryPoint::SESSION_KEY);
        $token = $tokenStorage->getToken();

        if (
            !is_array($pending)
            || null === $token
        ) {
            return $this->redirectToRoute('user_settings_index');
        }

        $session->set(
            '_security.main.target_path',
            $this->generateUrl('user_sudo_complete'),
        );

        return $this->starter->start(
            $request,
            $token,
        );
    }

    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    #[Route(
        path: '/complete',
        name: 'complete',
        methods: ['GET'],
    )]
    public function complete(Request $request): Response
    {
        $session = $request->getSession();
        $pending = $session->get(SudoReAuthenticationEntryPoint::SESSION_KEY);
        $session->remove(SudoReAuthenticationEntryPoint::SESSION_KEY);

        if (!is_array($pending)) {
            return $this->redirectToRoute('frontpage/index');
        }

        $next = $this->safeNextUrl($pending['next'] ?? null);
        if (!$this->sudoMode->isActive()) {
            $this->addFlash(
                AlertTypes::Warning->value,
                $this->translator->trans('Your identity could not be confirmed. Please try again.'),
            );

            return new RedirectResponse($next);
        }

        $stash = $pending['stash'] ?? null;
        if (
            is_string($stash)
            && '' !== $stash
        ) {
            $replayed = $this->replay->replay($stash);
            if (null !== $replayed) {
                return $replayed;
            }
        }

        return new RedirectResponse($next);
    }

    /**
     * Accepts only same-origin paths (`/...` but not `//...`). Anything else collapses to the site root, to prevent
     * open redirect via the stashed return address.
     */
    private function safeNextUrl(mixed $next): string
    {
        if (
            !is_string($next)
            || '' === $next
            || !str_starts_with(
                $next,
                '/',
            )
            || str_starts_with(
                $next,
                '//',
            )
        ) {
            return '/';
        }

        return $next;
    }
}
