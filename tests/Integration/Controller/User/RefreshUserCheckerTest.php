<?php

declare(strict_types=1);

namespace App\Tests\Integration\Controller\User;

use App\Entity\User\Enums\SecurityEventType;
use App\Entity\User\SecurityLog;
use App\Entity\User\User;
use App\Tests\Integration\DatabaseTestCase;
use App\Tests\Support\SignsInThroughTheKernel;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

use function array_filter;

/**
 * The firewall re-runs the user checker when it reloads the user from the session, so a change that makes the account
 * unusable ends the session on the next request rather than at the end of its lifetime.
 */
final class RefreshUserCheckerTest extends DatabaseTestCase
{
    use SignsInThroughTheKernel;

    private const int MEMBER = 8010;

    public function testAMemberDeletedWhileSignedInIsSignedOutOnTheNextRequest(): void
    {
        $user = $this->user();
        $cookies = $this->signedInCookies($user);

        $user->member->deleted = true;
        $this->entityManager->flush();

        $request = Request::create('/en');
        foreach ($cookies as $name => $value) {
            $request->cookies->set(
                $name,
                $value,
            );
        }

        $kernel = self::$kernel;
        self::assertInstanceOf(
            HttpKernelInterface::class,
            $kernel,
        );
        $kernel->handle(
            $request,
            HttpKernelInterface::MAIN_REQUEST,
            true,
        );

        self::assertNull(
            self::getContainer()->get(TokenStorageInterface::class)->getToken(),
        );

        $logged = array_filter(
            $this->entityManager->getRepository(SecurityLog::class)->findBy([
                'userIdentifier' => (string) self::MEMBER,
            ]),
            static fn (SecurityLog $log): bool => SecurityEventType::ReloginForced === $log->event,
        );
        self::assertCount(
            1,
            $logged,
        );
    }

    private function user(): User
    {
        $user = $this->entityManager->getRepository(User::class)->find(self::MEMBER);
        self::assertInstanceOf(
            User::class,
            $user,
        );

        return $user;
    }
}
