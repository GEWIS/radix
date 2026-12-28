<?php

declare(strict_types=1);

namespace App\Tests\Integration\Controller\User;

use App\Controller\User\ReleaseNotesController;
use App\Entity\User\Enums\UserRoles;
use App\Entity\User\User;
use App\Tests\Integration\DatabaseTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

final class ReleaseNotesControllerTest extends DatabaseTestCase
{
    private const int MEMBER = 8030;

    public function testArchiveRendersTheNewestReleasesWithLoadMoreAndReadMore(): void
    {
        $user = $this->authenticate();
        $this->pushRequest();

        $response = self::getContainer()->get(ReleaseNotesController::class)->index($user);

        self::assertSame(
            Response::HTTP_OK,
            $response->getStatusCode(),
        );

        $content = (string) $response->getContent();
        self::assertStringContainsString(
            'v5.11.2',
            $content,
        );
        self::assertStringNotContainsString(
            'v5.0.0',
            $content,
            'The oldest release only loads through the infinite scroll.',
        );
        self::assertStringContainsString(
            'data-controller="infinite-scroll"',
            $content,
        );
        self::assertStringContainsString(
            'data-controller="description-toggle"',
            $content,
        );
    }

    private function pushRequest(): void
    {
        $session = self::getContainer()->get('session.factory')->createSession();
        self::assertInstanceOf(
            FlashBagAwareSessionInterface::class,
            $session,
        );

        $request = Request::create('/en/whats-new');
        $request->attributes->set(
            '_route',
            'user_release_notes_index',
        );
        $request->setSession($session);
        self::getContainer()->get('request_stack')->push($request);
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
