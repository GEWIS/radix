<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service\Association;

use App\DataFixtures\Member\MemberPopulationFixture;
use App\Entity\Association\Enums\MeetingActivityVerbs;
use App\Entity\Association\Enums\MeetingDocumentCommentReactionType;
use App\Entity\Association\Enums\MeetingDocumentCommentRemovalKind;
use App\Entity\Association\Enums\MeetingDocumentCommentRemovalReason;
use App\Entity\Association\Enums\MeetingDocumentTag;
use App\Entity\Association\Meeting;
use App\Entity\Association\MeetingActivityLog;
use App\Entity\Association\MeetingDocument;
use App\Entity\Association\MeetingDocumentComment;
use App\Entity\Association\MeetingMinutes;
use App\Entity\Association\Member;
use App\Entity\Register\Enums\MembershipTypes;
use App\Entity\User\User;
use App\Exception\Association\CannotSpeak;
use App\Exception\Association\DiscussionClosed;
use App\Exception\Association\ThreadLocked;
use App\Repository\Association\MeetingDocumentRepository;
use App\Repository\Association\MeetingRepository;
use App\Service\Association\MeetingDocumentDiscussionService;
use App\Service\User\GdprService;
use App\Tests\Integration\DatabaseTestCase;
use DomainException;

use function count;
use function sprintf;
use function str_repeat;

/**
 * The write side of a document discussion: who may write, what a removal keeps, and how a reaction changes.
 */
final class MeetingDocumentDiscussionServiceTest extends DatabaseTestCase
{
    public function testAPostKeepsTheAuthorAndDocumentAsTheyWereWhenItWasWritten(): void
    {
        $document = $this->upcomingDocument('Agenda');
        $author = $this->user(8001);

        $comment = $this->service()->post(
            $document,
            $author->member,
            'How does this cover the committee budget?',
        );

        self::assertSame(
            $document->series,
            $comment->getSeries(),
        );
        self::assertSame(
            $author->member,
            $comment->getAuthor(),
        );
        self::assertSame(
            $author->getDisplayName(),
            $comment->authorName,
        );
        self::assertSame(
            $document->name,
            $comment->documentName,
        );
        self::assertSame(
            $document,
            $comment->getPostedUnder(),
        );
    }

    public function testAReplyIsFiledUnderTheCommentItAnswers(): void
    {
        $document = $this->upcomingDocument('Agenda');
        $author = $this->user(8001);

        $top = $this->service()->post(
            $document,
            $author->member,
            'A question.',
        );
        $reply = $this->service()->post(
            $document,
            $author->member,
            'An answer.',
            $top,
        );

        self::assertSame(
            $top,
            $reply->getParent(),
        );
        self::assertTrue($top->getReplies()->contains($reply));
    }

    public function testAPostToAClosedDocumentIsRefused(): void
    {
        $document = $this->completeDocument('Budget');
        $author = $this->user(8001);

        $this->expectException(DiscussionClosed::class);

        $this->service()->post(
            $document,
            $author->member,
            'Too late.',
        );
    }

    public function testAGraduateCannotPostToADiscussion(): void
    {
        $document = $this->upcomingDocument('Agenda');
        $graduate = $this->user(MemberPopulationFixture::GRADUATE);
        self::assertSame(
            MembershipTypes::Graduate,
            $graduate->member->type,
        );

        $this->expectException(CannotSpeak::class);

        $this->service()->post(
            $document,
            $graduate->member,
            'I would like to speak.',
        );
    }

    public function testAGraduateCannotReactToADiscussion(): void
    {
        $document = $this->upcomingDocument('Agenda');
        $author = $this->user(8001);
        $comment = $this->service()->post(
            $document,
            $author->member,
            'A question.',
        );
        $graduate = $this->user(MemberPopulationFixture::GRADUATE);

        $this->expectException(CannotSpeak::class);

        $this->service()->toggleReaction(
            $document,
            $comment,
            $graduate->member,
            MeetingDocumentCommentReactionType::Agree,
        );
    }

    public function testAGraduateCannotWithdrawOrUndoAWithdrawal(): void
    {
        $document = $this->upcomingDocument('Agenda');
        $author = $this->user(8001);
        $comment = $this->service()->post(
            $document,
            $author->member,
            'A question.',
        );
        $this->service()->withdraw(
            $comment,
            $document,
            $author,
        );

        // The author becomes a graduate after withdrawing: the comment stays withdrawn, and the author cannot
        // take part in the discussion any more.
        $author->member->type = MembershipTypes::Graduate;
        $this->entityManager->flush();

        try {
            $this->service()->withdraw(
                $comment,
                $document,
                $author,
            );
            self::fail('A graduate should not be able to withdraw their comment.');
        } catch (CannotSpeak) {
            // Expected.
        }

        try {
            $this->service()->restore(
                $comment,
                $document,
                $author,
            );
            self::fail('A graduate should not be able to undo a withdrawal.');
        } catch (CannotSpeak) {
            // Expected.
        }

        self::assertTrue($comment->isRemoved());
    }

    public function testOnlyTheAuthorCanWithdrawOrUndoAWithdrawal(): void
    {
        $document = $this->upcomingDocument('Agenda');
        $author = $this->user(8001);
        $other = $this->user(8002);
        $comment = $this->service()->post(
            $document,
            $author->member,
            'A question.',
        );

        try {
            $this->service()->withdraw(
                $comment,
                $document,
                $other,
            );
            self::fail('A member who did not write the comment cannot withdraw it.');
        } catch (DomainException $exception) {
            self::assertSame(
                'Only the author can withdraw this comment.',
                $exception->getMessage(),
            );
        }

        $this->service()->withdraw(
            $comment,
            $document,
            $author,
        );

        try {
            $this->service()->restore(
                $comment,
                $document,
                $other,
            );
            self::fail('A member who did not write the comment cannot undo a withdrawal.');
        } catch (DomainException $exception) {
            self::assertSame(
                'Only the author can undo a withdrawal.',
                $exception->getMessage(),
            );
        }

        self::assertTrue($comment->isRemoved());
    }

    public function testWithdrawingAndRemovingTwiceWriteOnce(): void
    {
        $document = $this->upcomingDocument('Agenda');
        $author = $this->user(8001);
        $board = $this->user(8000);
        $comment = $this->service()->post(
            $document,
            $author->member,
            'A question.',
        );

        $this->service()->withdraw(
            $comment,
            $document,
            $author,
        );
        $withdrawnAt = $comment->getRemovedAt();
        $this->service()->withdraw(
            $comment,
            $document,
            $author,
        );

        self::assertSame(
            $withdrawnAt,
            $comment->getRemovedAt(),
        );
        self::assertCount(
            1,
            $this->entityManager->getRepository(MeetingActivityLog::class)->findBy([
                'meeting' => $document->meeting,
                'verb' => MeetingActivityVerbs::CommentWithdrawn,
            ]),
        );

        $this->service()->restore(
            $comment,
            $document,
            $author,
        );
        $this->service()->removeByBoard(
            $comment,
            $document,
            $board,
            MeetingDocumentCommentRemovalReason::Unnecessary,
            null,
        );
        $removedAt = $comment->getRemovedAt();
        $this->service()->removeByBoard(
            $comment,
            $document,
            $board,
            MeetingDocumentCommentRemovalReason::Unnecessary,
            null,
        );

        self::assertSame(
            $removedAt,
            $comment->getRemovedAt(),
        );
        self::assertSame(
            MeetingDocumentCommentRemovalReason::Unnecessary,
            $comment->getRemovalReason(),
        );
        self::assertCount(
            1,
            $this->entityManager->getRepository(MeetingActivityLog::class)->findBy([
                'meeting' => $document->meeting,
                'verb' => MeetingActivityVerbs::CommentRemoved,
            ]),
        );
    }

    public function testAMemberCannotWithdrawAfterTheDiscussionClosed(): void
    {
        $document = $this->completeDocument('Budget');
        $comment = $document->series->getComments()->first();
        self::assertInstanceOf(
            MeetingDocumentComment::class,
            $comment,
        );
        $author = $this->user((int) $comment->getAuthor()?->lidnr);

        $this->expectException(DiscussionClosed::class);

        $this->service()->withdraw(
            $comment,
            $document,
            $author,
        );
    }

    public function testTheBoardCannotRemoveOrRestoreAfterTheDiscussionClosed(): void
    {
        $document = $this->completeDocument('Budget');
        $board = $this->user(8000);
        $comment = $document->series->getComments()->first();
        self::assertInstanceOf(
            MeetingDocumentComment::class,
            $comment,
        );

        try {
            $this->service()->removeByBoard(
                $comment,
                $document,
                $board,
                MeetingDocumentCommentRemovalReason::Unnecessary,
                null,
            );
            self::fail('The board should not be able to remove a comment after the discussion closed.');
        } catch (DiscussionClosed) {
            // Expected.
        }

        $removed = null;
        foreach ($document->series->getComments() as $candidate) {
            if ($candidate->isRemoved()) {
                $removed = $candidate;
                break;
            }
        }

        self::assertInstanceOf(
            MeetingDocumentComment::class,
            $removed,
        );

        $this->expectException(DiscussionClosed::class);

        $this->service()->restore(
            $removed,
            $document,
            $board,
        );
    }

    public function testAMemberCanWithdrawAndRestoreTheirOwnComment(): void
    {
        $document = $this->upcomingDocument('Agenda');
        $author = $this->user(8001);
        $comment = $this->service()->post(
            $document,
            $author->member,
            'Never mind.',
        );

        $this->service()->withdraw(
            $comment,
            $document,
            $author,
        );

        self::assertTrue($comment->isRemoved());
        self::assertTrue($comment->isLocked());
        self::assertSame(
            MeetingDocumentCommentRemovalKind::Withdrawn,
            $comment->getRemovalKind(),
        );
        self::assertSame(
            'Never mind.',
            $comment->body,
        );

        try {
            $this->service()->post(
                $document,
                $author->member,
                'A reply to a removed comment.',
                $comment,
            );
            self::fail('A removed comment should lock its sub-thread.');
        } catch (ThreadLocked) {
            // Expected.
        }

        $this->service()->restore(
            $comment,
            $document,
            $author,
        );

        self::assertFalse($comment->isRemoved());
        self::assertFalse($comment->isLocked());

        $reply = $this->service()->post(
            $document,
            $author->member,
            'A reply after restoring.',
            $comment,
        );
        self::assertSame(
            $comment,
            $reply->getParent(),
        );
    }

    public function testLockingAThreadStopsRepliesAndReactionsUntilUnlocked(): void
    {
        $document = $this->upcomingDocument('Agenda');
        $author = $this->user(8001);
        $board = $this->user(8000);
        $top = $this->service()->post(
            $document,
            $author->member,
            'A question.',
        );
        $reply = $this->service()->post(
            $document,
            $author->member,
            'An answer.',
            $top,
        );

        $this->service()->setThreadLocked(
            $top,
            $document,
            true,
            $board,
        );

        self::assertTrue($top->isLocked());
        self::assertTrue($reply->isThreadLocked());

        try {
            $this->service()->post(
                $document,
                $author->member,
                'Another reply.',
                $top,
            );
            self::fail('A locked thread should not accept a reply.');
        } catch (ThreadLocked) {
            // Expected.
        }

        try {
            $this->service()->toggleReaction(
                $document,
                $top,
                $author->member,
                MeetingDocumentCommentReactionType::Agree,
            );
            self::fail('A locked thread should not accept a reaction.');
        } catch (ThreadLocked) {
            // Expected.
        }

        $separate = $this->service()->post(
            $document,
            $author->member,
            'A separate question.',
        );
        self::assertNull($separate->getParent());

        $this->service()->setThreadLocked(
            $top,
            $document,
            false,
            $board,
        );

        self::assertFalse($top->isLocked());
        $this->service()->post(
            $document,
            $author->member,
            'A reply after unlocking.',
            $top,
        );
        self::assertCount(
            2,
            $top->getReplies(),
        );
    }

    public function testACommentLockedByTheBoardCannotBeWithdrawn(): void
    {
        $document = $this->upcomingDocument('Agenda');
        $author = $this->user(8001);
        $board = $this->user(8000);
        $comment = $this->service()->post(
            $document,
            $author->member,
            'A question.',
        );

        $this->service()->setThreadLocked(
            $comment,
            $document,
            true,
            $board,
        );

        try {
            $this->service()->withdraw(
                $comment,
                $document,
                $author,
            );
            self::fail('Withdrawing would overwrite the lock and undoing the withdrawal would remove the lock.');
        } catch (ThreadLocked) {
            // Expected.
        }

        self::assertTrue($comment->isLocked());
        self::assertSame(
            $board,
            $comment->getLockedBy(),
        );
        self::assertFalse($comment->isRemoved());
    }

    public function testModerationFollowsTheAppearanceBeingViewed(): void
    {
        $upcoming = $this->upcomingDocument('Budget');
        $complete = $this->completeDocument('Budget');
        $author = $this->user(8001);
        $upcoming->removeTag(MeetingDocumentTag::Decision);
        $upcoming->addTag(MeetingDocumentTag::Discussion);
        $this->entityManager->flush();

        $comment = $this->service()->post(
            $upcoming,
            $author->member,
            'A question.',
        );

        try {
            $this->service()->withdraw(
                $comment,
                $complete,
                $author,
            );
            self::fail('The comment should not be reachable through another appearance.');
        } catch (DomainException $exception) {
            self::assertSame(
                'That comment belongs to another document.',
                $exception->getMessage(),
            );
        }
    }

    public function testAnEarlierAppearanceCannotBeChangedThroughALaterOne(): void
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

        // The copy is marked for decision in the seed; opening it makes the discussion writable.
        $upcoming->removeTag(MeetingDocumentTag::Decision);
        $upcoming->addTag(MeetingDocumentTag::Discussion);
        $this->entityManager->flush();

        $author = $this->user((int) $comment->getAuthor()?->lidnr);
        $board = $this->user(8000);
        $member = $this->member(8000);

        $calls = [
            'reply' => fn () => $this->service()->post(
                $upcoming,
                $member,
                'A reply.',
                $comment,
            ),
            'reaction' => fn () => $this->service()->toggleReaction(
                $upcoming,
                $comment,
                $member,
                MeetingDocumentCommentReactionType::Agree,
            ),
            'withdrawal' => fn () => $this->service()->withdraw(
                $comment,
                $upcoming,
                $author,
            ),
            'removal' => fn () => $this->service()->removeByBoard(
                $comment,
                $upcoming,
                $board,
                MeetingDocumentCommentRemovalReason::Unnecessary,
                null,
            ),
            'lock' => fn () => $this->service()->setThreadLocked(
                $comment,
                $upcoming,
                true,
                $board,
            ),
        ];

        foreach ($calls as $action => $call) {
            try {
                $call();
                self::fail(sprintf('The %s should not reach an earlier appearance.', $action));
            } catch (DomainException $exception) {
                self::assertSame(
                    'That comment belongs to another document.',
                    $exception->getMessage(),
                );
            }
        }

        $removed = null;
        foreach ($complete->series->getComments() as $candidate) {
            if ($candidate->isRemoved()) {
                $removed = $candidate;
                break;
            }
        }

        self::assertInstanceOf(
            MeetingDocumentComment::class,
            $removed,
        );

        try {
            $this->service()->restore(
                $removed,
                $upcoming,
                $board,
            );
            self::fail('The restore should not reach an earlier appearance.');
        } catch (DomainException $exception) {
            self::assertSame(
                'That comment belongs to another document.',
                $exception->getMessage(),
            );
        }
    }

    public function testARemovedCommentCannotBeUnlocked(): void
    {
        $document = $this->upcomingDocument('Agenda');
        $author = $this->user(8001);
        $board = $this->user(8000);
        $comment = $this->service()->post(
            $document,
            $author->member,
            'The original text.',
        );

        $this->service()->removeByBoard(
            $comment,
            $document,
            $board,
            MeetingDocumentCommentRemovalReason::Unnecessary,
            null,
        );

        self::assertTrue($comment->isThreadLocked());

        $this->expectException(ThreadLocked::class);

        $this->service()->setThreadLocked(
            $comment,
            $document,
            false,
            $board,
        );
    }

    public function testTheBoardRemovesWithAReasonAndKeepsTheOriginalText(): void
    {
        $document = $this->upcomingDocument('Agenda');
        $author = $this->user(8001);
        $board = $this->user(8000);
        $comment = $this->service()->post(
            $document,
            $author->member,
            'The original text.',
        );

        $this->service()->removeByBoard(
            $comment,
            $document,
            $board,
            MeetingDocumentCommentRemovalReason::Unnecessary,
            null,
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
        self::assertSame(
            'The original text.',
            $comment->body,
        );
        self::assertTrue($comment->isLocked());
    }

    public function testAnotherReasonNeedsAnExplanation(): void
    {
        $document = $this->upcomingDocument('Agenda');
        $author = $this->user(8001);
        $board = $this->user(8000);
        $comment = $this->service()->post(
            $document,
            $author->member,
            'The original text.',
        );

        $this->expectException(DomainException::class);

        $this->service()->removeByBoard(
            $comment,
            $document,
            $board,
            MeetingDocumentCommentRemovalReason::Other,
            ' ',
        );
    }

    public function testModerationIsInTheActivityLog(): void
    {
        $document = $this->upcomingDocument('Agenda');
        $author = $this->user(8001);
        $board = $this->user(8000);
        $comment = $this->service()->post(
            $document,
            $author->member,
            'The original text.',
        );

        $this->service()->removeByBoard(
            $comment,
            $document,
            $board,
            MeetingDocumentCommentRemovalReason::Unnecessary,
            null,
        );

        $this->service()->restore(
            $comment,
            $document,
            $board,
        );

        $this->service()->withdraw(
            $comment,
            $document,
            $author,
        );

        $log = $this->entityManager->getRepository(MeetingActivityLog::class);

        foreach (
            [
                MeetingActivityVerbs::CommentRemoved,
                MeetingActivityVerbs::CommentRestored,
                MeetingActivityVerbs::CommentWithdrawn,
            ] as $verb
        ) {
            self::assertNotEmpty(
                $log->findBy([
                    'meeting' => $document->meeting,
                    'verb' => $verb,
                ]),
                sprintf(
                    'The activity log should contain a %s entry.',
                    $verb->value,
                ),
            );
        }
    }

    public function testAnExplanationThatIsTooLongIsRefused(): void
    {
        $document = $this->upcomingDocument('Agenda');
        $author = $this->user(8001);
        $board = $this->user(8000);
        $comment = $this->service()->post(
            $document,
            $author->member,
            'The original text.',
        );

        $this->expectException(DomainException::class);

        $this->service()->removeByBoard(
            $comment,
            $document,
            $board,
            MeetingDocumentCommentRemovalReason::Other,
            str_repeat(
                'a',
                MeetingDocumentComment::MAX_REASON_TEXT_LENGTH + 1,
            ),
        );
    }

    public function testReactionsToggleAndChange(): void
    {
        $document = $this->upcomingDocument('Agenda');
        $author = $this->user(8001);
        $comment = $this->service()->post(
            $document,
            $author->member,
            'A question.',
        );

        $this->service()->toggleReaction(
            $document,
            $comment,
            $author->member,
            MeetingDocumentCommentReactionType::Agree,
        );
        self::assertSame(
            ['agree' => 1],
            $comment->getReactionCounts(),
        );
        self::assertSame(
            MeetingDocumentCommentReactionType::Agree,
            $comment->getReactionOf($author->member),
        );

        $this->service()->toggleReaction(
            $document,
            $comment,
            $author->member,
            MeetingDocumentCommentReactionType::Agree,
        );
        self::assertSame(
            [],
            $comment->getReactionCounts(),
        );

        $this->service()->toggleReaction(
            $document,
            $comment,
            $author->member,
            MeetingDocumentCommentReactionType::Disagree,
        );
        self::assertSame(
            MeetingDocumentCommentReactionType::Disagree,
            $comment->getReactionOf($author->member),
        );
    }

    public function testAReactionToAClosedDocumentIsRefused(): void
    {
        $document = $this->completeDocument('Budget');
        $comment = $document->series->getComments()->first();
        self::assertInstanceOf(
            MeetingDocumentComment::class,
            $comment,
        );
        $member = $this->member(8001);

        $this->expectException(DiscussionClosed::class);

        $this->service()->toggleReaction(
            $document,
            $comment,
            $member,
            MeetingDocumentCommentReactionType::Agree,
        );
    }

    public function testCommentsAndReactionsAreInTheGdprExport(): void
    {
        $document = $this->upcomingDocument('Agenda');
        $author = $this->user(8001);
        $comment = $this->service()->post(
            $document,
            $author->member,
            'A question.',
        );
        $this->service()->toggleReaction(
            $document,
            $comment,
            $author->member,
            MeetingDocumentCommentReactionType::Agree,
        );

        $export = self::getContainer()->get(GdprService::class)->collectMemberData($author->member);

        self::assertNotEmpty($export['meetings']['document_comments']);
        self::assertNotEmpty($export['meetings']['document_comment_reactions']);
        self::assertGreaterThan(
            0,
            count($export['meetings']['document_comments']),
        );
    }

    private function service(): MeetingDocumentDiscussionService
    {
        return self::getContainer()->get(MeetingDocumentDiscussionService::class);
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

    private function user(int $lidnr): User
    {
        $user = $this->entityManager->getRepository(User::class)->find($lidnr);
        self::assertInstanceOf(
            User::class,
            $user,
        );

        return $user;
    }

    private function member(int $lidnr): Member
    {
        return $this->user($lidnr)->member;
    }
}
