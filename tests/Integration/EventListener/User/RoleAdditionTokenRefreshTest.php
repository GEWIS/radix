<?php

declare(strict_types=1);

namespace App\Tests\Integration\EventListener\User;

use App\Entity\Association\BodyMember;
use App\Entity\User\Enums\SecurityEventType;
use App\Entity\User\Enums\UserRoles;
use App\Entity\User\SecurityLog;
use App\Entity\User\User;
use App\Tests\Integration\DatabaseTestCase;
use App\Tests\Support\SignsInThroughTheKernel;
use DateTimeImmutable;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

use function array_filter;
use function array_values;
use function count;

/**
 * A role gained while signed in should reach the session without forcing a sign-in, while losing a role still ends the
 * session. Installing a member in a body is the ordinary way an account gains ROLE_ACTIVE_MEMBER.
 */
final class RoleAdditionTokenRefreshTest extends DatabaseTestCase
{
    use SignsInThroughTheKernel;

    private const int BODY_DISCHARGED = 8020;
    private const int BODY_ORDINARY = 8005;

    public function testAnInstallationRefreshesTheSessionTokenWithTheActiveMemberRole(): void
    {
        $user = $this->user(self::BODY_DISCHARGED);
        self::assertNotContains(
            UserRoles::ActiveMember->value,
            $user->getRoles(),
        );
        $cookies = $this->signedInCookies($user);

        $bodyMember = $this->entityManager->getRepository(BodyMember::class)->findOneBy([
            'member' => $user->member,
        ]);
        self::assertInstanceOf(
            BodyMember::class,
            $bodyMember,
        );
        self::assertNotNull($bodyMember->dischargeDate);
        $bodyMember->dischargeDate = null;
        $this->entityManager->flush();
        $this->entityManager->clear();

        $before = count($this->reloginForcedLogs(self::BODY_DISCHARGED));
        $response = $this->dispatch(
            '/en/user/settings',
            $cookies,
        );

        self::assertSame(
            Response::HTTP_OK,
            $response->getStatusCode(),
        );

        $token = $this->tokenStorage()->getToken();
        self::assertInstanceOf(
            UsernamePasswordToken::class,
            $token,
        );
        $refreshed = $this->user(self::BODY_DISCHARGED);
        self::assertContains(
            UserRoles::ActiveMember->value,
            $refreshed->getRoles(),
        );
        self::assertSame(
            $refreshed->getRoles(),
            $token->getRoleNames(),
        );
        self::assertSame(
            (string) self::BODY_DISCHARGED,
            $token->getUserIdentifier(),
        );
        self::assertCount(
            $before,
            $this->reloginForcedLogs(self::BODY_DISCHARGED),
        );

        // The response has to write the rebuilt token back to the session, or this request sees the old roles again.
        $cookies = $this->withResponseCookies(
            $response,
            $cookies,
        );
        $response = $this->dispatch(
            '/en/user/settings',
            $cookies,
        );

        self::assertSame(
            Response::HTTP_OK,
            $response->getStatusCode(),
        );
        $token = $this->tokenStorage()->getToken();
        self::assertInstanceOf(
            UsernamePasswordToken::class,
            $token,
        );
        self::assertSame(
            $refreshed->getRoles(),
            $token->getRoleNames(),
        );
        self::assertCount(
            $before,
            $this->reloginForcedLogs(self::BODY_DISCHARGED),
        );
    }

    public function testDischargingTheOnlyBodyInstallationStillRequiresSigningInAgain(): void
    {
        $user = $this->user(self::BODY_ORDINARY);
        self::assertContains(
            UserRoles::ActiveMember->value,
            $user->getRoles(),
        );
        $cookies = $this->signedInCookies($user);

        $bodyMembers = $this->entityManager->getRepository(BodyMember::class)->findBy([
            'member' => $user->member,
        ]);
        $discharged = 0;
        foreach ($bodyMembers as $bodyMember) {
            if (null !== $bodyMember->dischargeDate) {
                continue;
            }

            $bodyMember->dischargeDate = new DateTimeImmutable('-1 day');
            $discharged++;
        }

        self::assertGreaterThan(
            0,
            $discharged,
        );
        $this->entityManager->flush();
        $this->entityManager->clear();

        $before = count($this->reloginForcedLogs(self::BODY_ORDINARY));
        $this->dispatch(
            '/en',
            $cookies,
        );

        self::assertNull($this->tokenStorage()->getToken());
        self::assertCount(
            $before + 1,
            $this->reloginForcedLogs(self::BODY_ORDINARY),
        );
    }

    /**
     * @param array<string, string> $cookies
     */
    private function dispatch(
        string $path,
        array $cookies,
    ): Response {
        $request = Request::create($path);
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

        return $kernel->handle(
            $request,
            HttpKernelInterface::MAIN_REQUEST,
            true,
        );
    }

    /**
     * @param array<string, string> $cookies
     *
     * @return array<string, string>
     */
    private function withResponseCookies(
        Response $response,
        array $cookies,
    ): array {
        foreach ($response->headers->getCookies() as $cookie) {
            $value = $cookie->getValue();
            if (
                null === $value
                || '' === $value
            ) {
                unset($cookies[$cookie->getName()]);

                continue;
            }

            $cookies[$cookie->getName()] = $value;
        }

        return $cookies;
    }

    private function tokenStorage(): TokenStorageInterface
    {
        $storage = self::getContainer()->get('security.token_storage');
        self::assertInstanceOf(
            TokenStorageInterface::class,
            $storage,
        );

        return $storage;
    }

    private function user(int $lidnr): User
    {
        $user = $this->entityManager->getRepository(User::class)->find($lidnr);
        self::assertInstanceOf(
            User::class,
            $user,
        );

        return $user;
    }

    /**
     * @return list<SecurityLog>
     */
    private function reloginForcedLogs(int $lidnr): array
    {
        return array_values(array_filter(
            $this->entityManager->getRepository(SecurityLog::class)->findBy([
                'userIdentifier' => (string) $lidnr,
            ]),
            static fn (SecurityLog $log): bool => SecurityEventType::ReloginForced === $log->event,
        ));
    }
}
