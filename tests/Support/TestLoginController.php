<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Entity\User\User;
use App\Repository\User\UserRepository;
use App\Security\User\SudoMode;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Security\Core\Authentication\AuthenticationMethod;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Http\Util\TargetPathTrait;

use function is_string;
use function serialize;
use function time;

/**
 * Signs a browser test in without an identity provider. Only registered under the test kernel; production has no
 * route to this controller.
 */
final readonly class TestLoginController
{
    use TargetPathTrait;

    public function __construct(
        private UserRepository $userRepository,
        private SudoMode $sudoMode,
        private TokenStorageInterface $tokenStorage,
    ) {
    }

    public function login(Request $request): Response
    {
        $lidnr = $request->query->getInt(
            'lidnr',
            8000,
        );
        $user = $this->userRepository->find($lidnr);
        if (null === $user) {
            throw new NotFoundHttpException('The seed is expected to contain a user for member ' . $lidnr . '.');
        }

        $session = $request->getSession();
        $target = $this->getTargetPath(
            $session,
            'main',
        );
        $this->removeTargetPath(
            $session,
            'main',
        );

        $current = $this->tokenStorage->getToken()?->getUser();
        // Switching accounts moves to a new session id while the old session stays readable, so responses to requests
        // that started before the switch keep the old identity and cannot replace the browser's new session cookie.
        if (
            !$current instanceof User
            || $current->lidnr !== $user->lidnr
        ) {
            $session->migrate(false);
        }

        $token = new UsernamePasswordToken(
            $user,
            'main',
            $user->getRoles(),
        );
        $token->setAuthenticationProofs([
            AuthenticationMethod::MULTIPLE_FACTORS => time(),
        ]);
        $session->set(
            '_security_main',
            serialize($token),
        );
        $this->tokenStorage->setToken($token);
        $this->sudoMode->grant();

        return new RedirectResponse(
            is_string($target) && '' !== $target
                ? $target
                : '/en/',
        );
    }
}
