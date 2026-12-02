<?php

declare(strict_types=1);

namespace App\Tests\Integration\Controller\Decision;

use App\Controller\Decision\MeetingDocumentDiscussionController;
use App\Entity\Decision\Enums\MeetingDocumentCommentRemovalKind;
use App\Entity\Decision\Enums\MeetingDocumentCommentRemovalReason;
use App\Entity\Decision\Meeting;
use App\Entity\Decision\MeetingDocument;
use App\Entity\Decision\MeetingDocumentComment;
use App\Entity\Decision\MeetingMinutes;
use App\Entity\User\Enums\UserRoles;
use App\Entity\User\User;
use App\Repository\Decision\MeetingDocumentRepository;
use App\Repository\Decision\MeetingRepository;
use App\Service\Decision\MeetingDocumentDiscussionService;
use App\Tests\Integration\DatabaseTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * The discussion page and the three moderation endpoints. Actions are invoked directly with the user on the token
 * storage, as the other controller tests do; the CSRF attribute is a kernel concern and is not part of these calls.
 */
final class MeetingDocumentDiscussionControllerTest extends DatabaseTestCase
{
    public function testTheDiscussionPageRendersForAMember(): void
    {
        $this->authenticate(8001);
        $this->pushRequest();
        $document = $this->upcomingDocument('Agenda');

        $response = $this->controller()->discussion(
            'gmm',
            $document->meeting->number,
            $document,
        );

        self::assertSame(
            Response::HTTP_OK,
            $response->getStatusCode(),
        );
        self::assertStringContainsString(
            'Agenda',
            (string) $response->getContent(),
        );
        self::assertStringContainsString(
            'Discussion',
            (string) $response->getContent(),
        );
    }

    public function testADocumentUnderAnotherMeetingIsNotFound(): void
    {
        $this->authenticate(8001);
        $this->pushRequest();
        $document = $this->completeDocument('Budget');
        $upcoming = $this->upcomingMeeting();

        $this->expectException(NotFoundHttpException::class);

        $this->controller()->discussion(
            'gmm',
            $upcoming->number,
            $document,
        );
    }

    public function testTheAuthorCanWithdrawAndRestoreAComment(): void
    {
        $document = $this->upcomingDocument('Agenda');
        $author = $this->user(8001);
        $comment = $this->comment(
            $document,
            $author,
            'A question.',
        );

        $this->authenticate(8001);
        $this->pushRequest();

        $response = $this->controller()->withdraw(
            'gmm',
            $document->meeting->number,
            $document,
            $comment,
            $author,
        );

        self::assertSame(
            Response::HTTP_SEE_OTHER,
            $response->getStatusCode(),
        );
        self::assertTrue($comment->isRemoved());
        self::assertSame(
            MeetingDocumentCommentRemovalKind::Withdrawn,
            $comment->getRemovalKind(),
        );

        $this->controller()->restore(
            'gmm',
            $document->meeting->number,
            $document,
            $comment,
            $author,
        );

        self::assertFalse($comment->isRemoved());
    }

    public function testTheBoardRemovesACommentWithAReason(): void
    {
        $document = $this->upcomingDocument('Agenda');
        $author = $this->user(8001);
        $board = $this->user(8000);
        $comment = $this->comment(
            $document,
            $author,
            'A question.',
        );

        $this->authenticate(8000);
        $this->pushRequest();

        $request = Request::create(
            '/',
            'POST',
            ['reason' => 'unnecessary'],
        );
        $response = $this->controller()->remove(
            $request,
            'gmm',
            $document->meeting->number,
            $document,
            $comment,
            $board,
        );

        self::assertSame(
            Response::HTTP_SEE_OTHER,
            $response->getStatusCode(),
        );
        self::assertTrue($comment->isRemoved());
        self::assertSame(
            MeetingDocumentCommentRemovalKind::RemovedByBoard,
            $comment->getRemovalKind(),
        );
        self::assertSame(
            MeetingDocumentCommentRemovalReason::Unnecessary,
            $comment->getRemovalReason(),
        );
    }

    public function testANonBoardMemberCannotRemoveAComment(): void
    {
        $document = $this->upcomingDocument('Agenda');
        $author = $this->user(8001);
        $comment = $this->comment(
            $document,
            $author,
            'A question.',
        );

        $this->authenticate(8001);
        $this->pushRequest();

        $this->expectException(AccessDeniedException::class);

        $this->controller()->remove(
            Request::create(
                '/',
                'POST',
                ['reason' => 'unnecessary'],
            ),
            'gmm',
            $document->meeting->number,
            $document,
            $comment,
            $author,
        );
    }

    public function testACommentFromAnotherDocumentIsNotFound(): void
    {
        $budget = $this->completeDocument('Budget');
        $comment = $budget->series->getComments()->first();
        self::assertInstanceOf(
            MeetingDocumentComment::class,
            $comment,
        );
        $document = $this->upcomingDocument('Agenda');

        $this->authenticate(8000);
        $this->pushRequest();

        $this->expectException(NotFoundHttpException::class);

        $this->controller()->remove(
            Request::create(
                '/',
                'POST',
                ['reason' => 'unnecessary'],
            ),
            'gmm',
            $document->meeting->number,
            $document,
            $comment,
            $this->user(8000),
        );
    }

    public function testACommentFromAnEarlierAppearanceIsNotFoundAtALaterOne(): void
    {
        $complete = $this->completeDocument('Budget');
        $upcoming = $this->upcomingDocument('Budget');
        $comment = $complete->series->getComments()->first();
        self::assertInstanceOf(
            MeetingDocumentComment::class,
            $comment,
        );
        self::assertSame(
            $complete,
            $comment->getPostedUnder(),
        );

        $this->authenticate(8000);
        $this->pushRequest();

        $this->expectException(NotFoundHttpException::class);

        $this->controller()->remove(
            Request::create(
                '/',
                'POST',
                ['reason' => 'unnecessary'],
            ),
            'gmm',
            $upcoming->meeting->number,
            $upcoming,
            $comment,
            $this->user(8000),
        );
    }

    private function controller(): MeetingDocumentDiscussionController
    {
        return self::getContainer()->get(MeetingDocumentDiscussionController::class);
    }

    private function comment(
        MeetingDocument $document,
        User $author,
        string $body,
    ): MeetingDocumentComment {
        return self::getContainer()->get(MeetingDocumentDiscussionService::class)->post(
            $document,
            $author->member,
            $author,
            $body,
        );
    }

    private function upcomingMeeting(): Meeting
    {
        $meeting = self::getContainer()->get(MeetingRepository::class)->findUpcomingALVs()[0];
        self::assertInstanceOf(
            Meeting::class,
            $meeting,
        );

        return $meeting;
    }

    private function upcomingDocument(string $name): MeetingDocument
    {
        return $this->documentNamed(
            $this->upcomingMeeting(),
            $name,
        );
    }

    private function completeDocument(string $name): MeetingDocument
    {
        $minutes = $this->entityManager->getRepository(MeetingMinutes::class)->findAll()[0];
        self::assertInstanceOf(
            MeetingMinutes::class,
            $minutes,
        );

        return $this->documentNamed(
            $minutes->meeting,
            $name,
        );
    }

    private function documentNamed(
        Meeting $meeting,
        string $name,
    ): MeetingDocument {
        foreach (self::getContainer()->get(MeetingDocumentRepository::class)->findForMeeting($meeting) as $document) {
            if ($document->name === $name) {
                return $document;
            }
        }

        self::fail('The seed does not contain the document ' . $name . '.');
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

    private function authenticate(int $lidnr): void
    {
        $roles = [UserRoles::User->value];
        if (8000 === $lidnr) {
            $roles[] = UserRoles::Board->value;
        }

        self::getContainer()->get('security.token_storage')->setToken(
            new UsernamePasswordToken(
                $this->user($lidnr),
                'main',
                $roles,
            ),
        );
    }

    private function pushRequest(): Request
    {
        $session = self::getContainer()->get('session.factory')->createSession();
        self::assertInstanceOf(
            FlashBagAwareSessionInterface::class,
            $session,
        );

        $request = new Request();
        $request->setLocale('en');
        $request->setSession($session);
        self::getContainer()->get('request_stack')->push($request);

        return $request;
    }
}
