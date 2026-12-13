<?php

declare(strict_types=1);

namespace App\Tests\Integration\LiveComponent\Association;

use App\DataFixtures\Member\MemberPopulationFixture;
use App\Entity\Association\Enums\MeetingDocumentCommentReactionType;
use App\Entity\Association\Meeting;
use App\Entity\Association\MeetingDocument;
use App\Entity\Association\MeetingDocumentComment;
use App\Entity\Association\MeetingDocumentVersion;
use App\Entity\Association\MeetingMinutes;
use App\Entity\User\Enums\UserRoles;
use App\Entity\User\User;
use App\Repository\Association\MeetingDocumentRepository;
use App\Repository\Association\MeetingRepository;
use App\Security\User\SudoMode;
use App\Tests\Integration\DatabaseTestCase;
use App\Twig\Components\Association\MeetingDocumentDiscussion;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

use function count;

/**
 * The live actions of a document discussion: writing, replying, reacting, and the withdrawal and removal of a
 * comment. The component re-checks the document itself on every action, so these exercise the real instance and its
 * real services after authenticating on the token storage.
 */
final class MeetingDocumentDiscussionTest extends DatabaseTestCase
{
    public function testPostingAddsACommentWithTheMemberName(): void
    {
        $document = $this->upcomingDocument('Agenda');
        $component = $this->component(
            $document,
            8001,
        );
        $before = count($component->currentComments());

        $component->content = 'How does this cover the committee budget?';
        $component->post();

        self::assertNull($component->problem);
        self::assertCount(
            $before + 1,
            $component->currentComments(),
        );
        self::assertSame(
            '',
            $component->content,
        );

        $comment = $component->currentComments()[$before];
        self::assertSame(
            $this->user(8001)->getDisplayName(),
            $comment->authorName,
        );
        self::assertSame(
            $document->getLatestVersion()?->versionLabel,
            $comment->postedUnderVersionLabel,
        );
    }

    public function testPostingIsRateLimitedPerMember(): void
    {
        $component = $this->component(
            $this->upcomingDocument('Agenda'),
            8001,
        );

        // The component() helper gave the member a fresh window; fill it completely.
        $limiter = self::getContainer()->get('limiter.meeting_document_comment');
        self::assertInstanceOf(
            RateLimiterFactory::class,
            $limiter,
        );
        $accepted = true;
        while ($accepted) {
            $accepted = $limiter->create('8001')->consume()->isAccepted();
        }

        $component->content = 'One more.';
        $component->post();

        self::assertSame(
            'You have posted a lot of comments recently; please try again later.',
            $component->problem,
        );

        // The filesystem cache outlives the run: hand the member a fresh window, so a later test that posts as
        // this member without the component() helper does not hit an exhausted window.
        $limiter->create('8001')->reset();
    }

    public function testReactingIsRateLimitedPerMember(): void
    {
        $component = $this->component(
            $this->upcomingDocument('Agenda'),
            8001,
        );
        $component->content = 'A question.';
        $component->post();
        $comment = $this->postedComment($component);

        $limiter = self::getContainer()->get('limiter.meeting_document_reaction');
        self::assertInstanceOf(
            RateLimiterFactory::class,
            $limiter,
        );
        $accepted = true;
        while ($accepted) {
            $accepted = $limiter->create('8001')->consume()->isAccepted();
        }

        $component->react(
            (int) $comment->id,
            MeetingDocumentCommentReactionType::Agree->value,
        );

        self::assertSame(
            'You have reacted to a lot of comments recently; please try again later.',
            $component->problem,
        );

        $limiter->create('8001')->reset();
    }

    public function testAReplyIsFiledUnderItsParentAndOpensTheThread(): void
    {
        $component = $this->component(
            $this->upcomingDocument('Agenda'),
            8001,
        );
        $component->content = 'A question.';
        $component->post();
        $top = $this->postedComment($component);

        $component->startReply((int) $top->id);
        $component->replyContent = 'An answer.';
        $component->reply((int) $top->id);

        self::assertNull($component->problem);
        self::assertCount(
            1,
            $top->getReplies(),
        );
        self::assertNull($component->replyTo);
        self::assertSame(
            $top->id,
            $component->expanded,
        );
    }

    public function testABoardMemberCanPostAComment(): void
    {
        $component = $this->component(
            $this->upcomingDocument('Agenda'),
            8000,
            [
                UserRoles::User->value,
                UserRoles::Board->value,
            ],
        );

        $component->content = 'The board answers.';
        $component->post();

        $posted = $this->postedComment($component);
        self::assertSame(
            'The board answers.',
            $posted->body,
        );
        self::assertSame(
            $this->user(8000)->getDisplayName(),
            $posted->authorName,
        );
        self::assertTrue($component->isBoard());
    }

    public function testTheBoardCanLockAndUnlockAThread(): void
    {
        $component = $this->component(
            $this->upcomingDocument('Agenda'),
            8000,
            [
                UserRoles::User->value,
                UserRoles::Board->value,
            ],
            sudo: true,
        );
        $component->content = 'A question.';
        $component->post();
        $comment = $this->postedComment($component);

        $component->toggleThreadLock((int) $comment->id);

        self::assertTrue($comment->isLocked());
        self::assertTrue($component->threadLocked($comment));

        $component->toggleThreadLock((int) $comment->id);

        self::assertFalse($comment->isLocked());
        self::assertFalse($component->threadLocked($comment));
    }

    public function testTheBoardNeedsSudoToLockAThread(): void
    {
        $document = $this->upcomingDocument('Agenda');
        $author = $this->component(
            $document,
            8001,
        );
        $author->content = 'A question.';
        $author->post();
        $comment = $this->postedComment($author);

        $board = $this->component(
            $document,
            8000,
            [
                UserRoles::User->value,
                UserRoles::Board->value,
            ],
        );

        $this->expectException(AccessDeniedException::class);
        $board->toggleThreadLock((int) $comment->id);
    }

    public function testACommentAboutAnEarlierVersionIsMarked(): void
    {
        $document = $this->upcomingDocument('Agenda');
        $component = $this->component(
            $document,
            8001,
        );
        $component->content = 'A question.';
        $component->post();
        $comment = $this->postedComment($component);

        self::assertFalse($component->isOlderVersion($comment));

        $version = new MeetingDocumentVersion();
        $version->setDocument($document);
        $version->versionLabel = 'v1.1';
        $version->path = 'test/agenda-v1.1.pdf';
        $this->entityManager->persist($version);
        $this->entityManager->flush();

        self::assertTrue($component->isOlderVersion($comment));
    }

    public function testPreviousMeetingsCommentsAreGroupedSeparately(): void
    {
        $document = $this->upcomingDocument('Budget');
        $component = $this->component(
            $document,
            8001,
        );

        foreach ($component->currentComments() as $comment) {
            self::assertSame(
                $document->id,
                $comment->getPostedUnder()?->id,
            );
        }

        $previous = $component->previousDiscussions();
        self::assertCount(
            1,
            $previous,
        );
        self::assertSame(
            $this->completeDocument('Budget')->id,
            $previous[0]->document->id,
        );
        self::assertNotEmpty($previous[0]->comments);

        foreach ($previous[0]->comments as $comment) {
            self::assertSame(
                $previous[0]->document->id,
                $comment->getPostedUnder()?->id,
            );
        }
    }

    public function testAReactionCanBeGivenChangedAndRemoved(): void
    {
        $component = $this->component(
            $this->upcomingDocument('Agenda'),
            8001,
        );
        $component->content = 'A question.';
        $component->post();
        $comment = $this->postedComment($component);

        $component->react(
            (int) $comment->id,
            MeetingDocumentCommentReactionType::Agree->value,
        );
        self::assertSame(
            MeetingDocumentCommentReactionType::Agree,
            $component->myReaction($comment),
        );

        $component->react(
            (int) $comment->id,
            MeetingDocumentCommentReactionType::Disagree->value,
        );
        self::assertSame(
            MeetingDocumentCommentReactionType::Disagree,
            $component->myReaction($comment),
        );

        $component->react(
            (int) $comment->id,
            MeetingDocumentCommentReactionType::Disagree->value,
        );
        self::assertNull($component->myReaction($comment));
    }

    public function testAPostAndReactionToAClosedDiscussionAreRefused(): void
    {
        $component = $this->component(
            $this->completeDocument('Budget'),
            8001,
        );
        $comment = $component->currentComments()[0];

        self::assertFalse($component->isOpen());

        $component->content = 'Too late.';
        $component->post();
        self::assertSame(
            'This discussion is closed.',
            $component->problem,
        );

        $component->problem = null;
        $component->react(
            (int) $comment->id,
            MeetingDocumentCommentReactionType::Agree->value,
        );
        self::assertSame(
            'This discussion is closed.',
            $component->problem,
        );
    }

    public function testAGraduateCanReadButCannotPostOrReply(): void
    {
        $document = $this->upcomingDocument('Agenda');
        $speaker = $this->component(
            $document,
            8001,
        );
        self::assertTrue($speaker->canSpeak());
        $speaker->content = 'A question.';
        $speaker->post();
        $comment = $this->postedComment($speaker);

        $graduate = $this->component(
            $document,
            MemberPopulationFixture::GRADUATE,
        );
        self::assertFalse($graduate->canSpeak());
        self::assertNotEmpty($graduate->currentComments());

        $before = count($graduate->currentComments());
        $graduate->content = 'I would like to speak.';
        $graduate->post();
        self::assertSame(
            'You can attend this meeting as a listener, but not take part in the discussion.',
            $graduate->problem,
        );
        self::assertCount(
            $before,
            $graduate->currentComments(),
        );

        $graduate->problem = null;
        $graduate->startReply((int) $comment->id);
        $graduate->replyContent = 'A reply.';
        $graduate->reply((int) $comment->id);
        self::assertSame(
            'You can attend this meeting as a listener, but not take part in the discussion.',
            $graduate->problem,
        );
        self::assertCount(
            0,
            $comment->getReplies(),
        );
    }

    public function testAGraduateCannotReactToAComment(): void
    {
        $document = $this->upcomingDocument('Agenda');
        $speaker = $this->component(
            $document,
            8001,
        );
        $speaker->content = 'A question.';
        $speaker->post();
        $comment = $this->postedComment($speaker);

        $graduate = $this->component(
            $document,
            MemberPopulationFixture::GRADUATE,
        );
        $graduate->react(
            (int) $comment->id,
            MeetingDocumentCommentReactionType::Agree->value,
        );

        self::assertSame(
            'You can attend this meeting as a listener, but not take part in the discussion.',
            $graduate->problem,
        );
        self::assertNull($graduate->myReaction($comment));
    }

    public function testACommentFromAnotherSeriesCannotBeReactedToThroughThisThread(): void
    {
        $component = $this->component(
            $this->upcomingDocument('Agenda'),
            8001,
        );
        $budget = $this->completeDocument('Budget');
        $other = $budget->series->getComments()->first();
        self::assertInstanceOf(
            MeetingDocumentComment::class,
            $other,
        );

        $this->expectException(AccessDeniedException::class);
        $component->react(
            (int) $other->id,
            MeetingDocumentCommentReactionType::Agree->value,
        );
    }

    public function testAnUnknownReactionIsRefused(): void
    {
        $component = $this->component(
            $this->upcomingDocument('Agenda'),
            8001,
        );

        $this->expectException(AccessDeniedException::class);
        $component->react(
            0,
            'indifferent',
        );
    }

    public function testTheAuthorIsIdentified(): void
    {
        $component = $this->component(
            $this->upcomingDocument('Agenda'),
            8001,
        );
        $component->content = 'A question.';
        $component->post();
        $comment = $this->postedComment($component);

        self::assertTrue($component->currentUserIsAuthor($comment));

        $other = $this->component(
            $this->upcomingDocument('Agenda'),
            8002,
        );
        self::assertFalse($other->currentUserIsAuthor($comment));
    }

    /**
     * The thread is ordered by creation, so the comment just posted is the last one.
     */
    private function postedComment(MeetingDocumentDiscussion $component): MeetingDocumentComment
    {
        $comments = $component->currentComments();

        return $comments[count($comments) - 1];
    }

    /**
     * @param list<string> $roles
     */
    private function component(
        MeetingDocument $document,
        int $lidnr,
        array $roles = [UserRoles::User->value],
        bool $sudo = false,
    ): MeetingDocumentDiscussion {
        $user = $this->user($lidnr);

        self::getContainer()->get('security.token_storage')->setToken(new UsernamePasswordToken(
            $user,
            'main',
            $roles,
        ));

        if ($sudo) {
            // SudoMode keeps the grant on the session the request carries, so push a request that carries one.
            $session = self::getContainer()->get('session.factory')->createSession();
            $request = new Request();
            $request->setSession($session);
            $request->cookies->set(
                $session->getName(),
                $session->getId(),
            );
            self::getContainer()->get('request_stack')->push($request);

            self::getContainer()->get(SudoMode::class)->grant();
        }

        // The limiters live in the filesystem cache, which outlives the test run: give the member a fresh window,
        // so repeated runs do not accumulate counts against the seeded members.
        foreach (['meeting_document_comment', 'meeting_document_reaction'] as $limiter) {
            $factory = self::getContainer()->get('limiter.' . $limiter);
            self::assertInstanceOf(
                RateLimiterFactory::class,
                $factory,
            );
            $factory->create(
                (string) $lidnr,
            )->reset();
        }

        $component = self::getContainer()->get(MeetingDocumentDiscussion::class);
        $component->document = $document;

        return $component;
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

    private function upcomingDocument(string $name): MeetingDocument
    {
        $meeting = self::getContainer()->get(MeetingRepository::class)->findUpcomingALVs()[0];
        self::assertInstanceOf(
            Meeting::class,
            $meeting,
        );

        return $this->documentNamed(
            $meeting,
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
}
