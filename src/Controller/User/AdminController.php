<?php

declare(strict_types=1);

namespace App\Controller\User;

use App\Entity\Application\Enums\AlertTypes;
use App\Entity\User\Enums\UserRoles;
use App\Entity\User\User;
use App\Repository\User\UserRepository;
use App\Service\User\MultiFactorService;
use App\Service\User\SessionManager;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

use function sprintf;

#[IsGranted(
    attribute: UserRoles::Admin->value,
    message: 'You are not allowed to administer users.',
)]
#[Route(
    path: '/admin/users',
    name: 'admin/users/',
)]
class AdminController extends AbstractController
{
    public function __construct(
        private readonly UserRepository $userRepository,
        private readonly MultiFactorService $multiFactorService,
        private readonly SessionManager $sessionManager,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: '',
        name: 'index',
    )]
    public function index(): Response
    {
        return $this->render('user/admin/index.html.twig');
    }

    /**
     * Security events in one list. It is not per account on purpose: the questions this list is for (where a
     * burst of failed sign-ins is coming from, whether a torn-down session happened to one member or to fifty) cannot
     * be asked of a per-account page.
     */
    #[Route(
        path: '/security-log',
        name: 'security-log',
    )]
    public function securityLog(): Response
    {
        return $this->render('user/admin/security-log.html.twig');
    }

    #[Route(
        path: '/{lidnr}/sessions',
        name: 'sessions',
        requirements: ['lidnr' => '\d+'],
        methods: ['GET'],
    )]
    public function userSessions(int $lidnr): Response
    {
        $user = $this->requireUser($lidnr);

        return $this->render(
            'user/admin/sessions.html.twig',
            [
                'subjectLabel' => sprintf(
                    '%d',
                    $user->lidnr,
                ),
                'sessions' => $this->sessionManager->getActiveSessions(
                    $user,
                    'main',
                ),
                'backRoute' => 'admin/users/index',
                'terminateRoute' => 'admin/users/sessions/terminate',
                'terminateAllRoute' => 'admin/users/sessions/terminate-all',
                'routeParams' => ['lidnr' => $user->lidnr],
                'mfaEnabled' => $user->isTotpAuthenticationEnabled(),
            ],
        );
    }

    #[IsCsrfTokenValid(
        id: new Expression('"admin_session_terminate-" ~ args["series"]'),
        tokenKey: '_csrf_token',
    )]
    #[Route(
        path: '/{lidnr}/sessions/{series}/terminate',
        name: 'sessions/terminate',
        requirements: ['lidnr' => '\d+'],
        methods: ['POST'],
    )]
    public function terminateUserSession(
        int $lidnr,
        string $series,
        Request $request,
    ): Response {
        $user = $this->requireUser($lidnr);

        $success = $this->sessionManager->terminateSession(
            $user,
            $series,
            $request,
            'main',
        );

        $this->flashSessionTerminated($success);

        return $this->redirectToRoute(
            'admin/users/sessions',
            ['lidnr' => $lidnr],
        );
    }

    #[IsCsrfTokenValid(
        id: 'admin_session_terminate_all',
        tokenKey: '_csrf_token',
    )]
    #[Route(
        path: '/{lidnr}/sessions/terminate-all',
        name: 'sessions/terminate-all',
        requirements: ['lidnr' => '\d+'],
        methods: ['POST'],
    )]
    public function terminateAllUserSessions(int $lidnr): Response
    {
        $user = $this->requireUser($lidnr);
        $count = $this->sessionManager->terminateAll(
            $user,
            'main',
        );

        $this->flashAllSessionsTerminated($count);

        return $this->redirectToRoute(
            'admin/users/sessions',
            ['lidnr' => $lidnr],
        );
    }

    #[IsCsrfTokenValid(
        id: new Expression('"admin_mfa_reset-" ~ args["lidnr"]'),
        tokenKey: '_csrf_token',
    )]
    #[Route(
        path: '/{lidnr}/mfa/reset',
        name: 'mfa/reset',
        requirements: ['lidnr' => '\d+'],
        methods: ['POST'],
    )]
    public function resetUserMfa(int $lidnr): Response
    {
        $user = $this->requireUser($lidnr);

        if (!$user->isTotpAuthenticationEnabled()) {
            $this->flashMfaNotEnabled();

            return $this->redirectToRoute('admin/users/index');
        }

        $this->multiFactorService->reset($user);

        $this->sessionManager->terminateAll(
            $user,
            'main',
        );

        $this->flashMfaReset();

        return $this->redirectToRoute('admin/users/index');
    }

    /**
     * The flashes the session and MFA screens show.
     */
    private function flashSessionTerminated(bool $success): void
    {
        $this->addFlash(
            $success ? AlertTypes::Success->value : AlertTypes::Warning->value,
            $this->translator->trans(
                $success
                    ? 'Session terminated.'
                    : 'Session not found or already expired.',
            ),
        );
    }

    private function flashAllSessionsTerminated(int $count): void
    {
        $this->addFlash(
            AlertTypes::Success->value,
            $this->translator->trans(
                '%count% session(s) terminated.',
                ['%count%' => $count],
            ),
        );
    }

    private function flashMfaNotEnabled(): void
    {
        $this->addFlash(
            AlertTypes::Warning->value,
            $this->translator->trans('Multi-factor authentication is not enabled for this user.'),
        );
    }

    private function flashMfaReset(): void
    {
        $this->addFlash(
            AlertTypes::Success->value,
            $this->translator->trans('MFA reset and all sessions terminated.'),
        );
    }

    private function requireUser(int $lidnr): User
    {
        $user = $this->userRepository->findOneBy(['lidnr' => $lidnr]);
        if (null === $user) {
            throw new NotFoundHttpException();
        }

        return $user;
    }
}
