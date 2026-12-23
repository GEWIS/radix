<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Security\User\SudoMode;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\SessionFactoryInterface;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\User\UserInterface;

use function serialize;

/**
 * The cookie a signed-in request needs, for a test that dispatches through the kernel rather than calling a
 * controller directly. The token is stored on the session; a session cookie is all the firewall needs to restore it.
 */
trait SignsInThroughTheKernel
{
    /**
     * @return array<string, string> cookie name => value, to set on every request of the test
     */
    private function signedInCookies(
        ?UserInterface $member = null,
        bool $sudo = true,
    ): array {
        $session = $this->newSession();
        $cookies = [$session->getName() => $session->getId()];

        if (null !== $member) {
            $this->signIn(
                $session,
                $member,
                'main',
                '/en/user/settings/general',
                $sudo,
            );
        }

        return $cookies;
    }

    /**
     * Signs one user in to one firewall on a session that may already contain another.
     */
    private function signIn(
        SessionInterface $session,
        UserInterface $user,
        string $firewall,
        string $insideFirewall,
        bool $sudo = true,
    ): void {
        $container = self::getContainer();

        $token = new UsernamePasswordToken(
            $user,
            $firewall,
            $user->getRoles(),
        );

        $session->set(
            '_security_' . $firewall,
            serialize($token),
        );
        $session->save();

        // The sudo grant records the firewall, which is resolved from the path. A request without a path matches no
        // firewall, and no grant is created.
        $request = Request::create($insideFirewall);
        $request->cookies->set(
            $session->getName(),
            $session->getId(),
        );
        $request->setSession($session);

        $requestStack = $container->get('request_stack');
        self::assertInstanceOf(
            RequestStack::class,
            $requestStack,
        );
        $requestStack->push($request);

        $tokenStorage = $container->get('security.token_storage');
        self::assertInstanceOf(
            TokenStorageInterface::class,
            $tokenStorage,
        );
        $tokenStorage->setToken($token);

        if ($sudo) {
            $container->get(SudoMode::class)->grant();
        }

        $requestStack->pop();

        // Cleared now that the grant has read the token. A request dispatched through the kernel is authenticated by
        // the firewall on its path, and a route outside every firewall has no listener to overwrite the token storage,
        // so a token left here makes that route respond as authenticated.
        $tokenStorage->setToken(null);
    }

    private function newSession(): SessionInterface
    {
        $factory = self::getContainer()->get('session.factory');
        self::assertInstanceOf(
            SessionFactoryInterface::class,
            $factory,
        );

        $session = $factory->createSession();

        // Started here so that it has an id. A session that has not been started returns an empty id, and a cookie
        // with an empty value restores no session.
        $session->start();

        return $session;
    }
}
