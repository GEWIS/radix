<?php

declare(strict_types=1);

namespace App\Service\Decision;

use App\Entity\Decision\Enums\MeetingActivityVerbs;
use App\Entity\Decision\Enums\MeetingDocumentCommentReactionType;
use App\Entity\Decision\Enums\MeetingDocumentCommentRemovalKind;
use App\Entity\Decision\Enums\MeetingDocumentCommentRemovalReason;
use App\Entity\Decision\MeetingDocument;
use App\Entity\Decision\MeetingDocumentComment;
use App\Entity\Decision\MeetingDocumentCommentReaction;
use App\Entity\Decision\Member;
use App\Entity\User\User;
use App\Exception\Decision\CannotSpeak;
use App\Exception\Decision\DiscussionClosed;
use App\Exception\Decision\ThreadLocked;
use App\Repository\Decision\MeetingDocumentCommentReactionRepository;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use DomainException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

use function mb_strlen;
use function trim;

/**
 * The write side of a meeting-document discussion. Comments belong to the document's series, so the same thread is
 * shown at every meeting the document appears at; the opening and closing rules come from the appearance being
 * viewed.
 */
final readonly class MeetingDocumentDiscussionService
{
    public function __construct(
        #[Autowire(service: 'doctrine.orm.application_entity_manager')]
        private EntityManagerInterface $entityManager,
        private MeetingDocumentCommentReactionRepository $reactionRepository,
        private MeetingActivityLogger $activityLogger,
    ) {
    }

    public function post(
        MeetingDocument $document,
        Member $author,
        User $actor,
        string $body,
        ?MeetingDocumentComment $parent = null,
    ): MeetingDocumentComment {
        $this->assertOpen($document);
        $this->assertMaySpeak($author);

        $body = trim($body);
        if (
            '' === $body
            || mb_strlen($body) > MeetingDocumentComment::MAX_BODY_LENGTH
        ) {
            throw new DomainException('A comment needs text and must stay within the limit.');
        }

        if (null !== $parent) {
            $this->assertCommentInDocument(
                $document,
                $parent,
            );
        }

        if (
            null !== $parent
            && $parent->isThreadLocked()
        ) {
            throw new ThreadLocked();
        }

        $comment = new MeetingDocumentComment();
        $comment->setSeries($document->series);
        $comment->setParent($parent);
        $comment->setAuthor($author);
        $comment->authorName = $actor->getDisplayName();
        $comment->documentName = $document->name;
        $comment->postedUnderVersionLabel = $document->getLatestVersion()?->versionLabel;
        $comment->body = $body;
        $comment->setPostedUnder($document);

        $this->entityManager->persist($comment);
        $this->entityManager->flush();

        return $comment;
    }

    public function toggleReaction(
        MeetingDocument $document,
        MeetingDocumentComment $comment,
        Member $member,
        MeetingDocumentCommentReactionType $type,
    ): void {
        $this->assertOpen($document);
        $this->assertMaySpeak($member);

        $this->assertCommentInDocument(
            $document,
            $comment,
        );

        if ($comment->isThreadLocked()) {
            throw new ThreadLocked();
        }

        $existing = $this->reactionRepository->findOneByCommentAndMember(
            $comment,
            $member,
        );

        if (null === $existing) {
            $reaction = new MeetingDocumentCommentReaction();
            $reaction->member = $member;
            $reaction->type = $type;
            $comment->addReaction($reaction);

            $this->entityManager->persist($reaction);
            $this->entityManager->flush();

            return;
        }

        if ($existing->type === $type) {
            $comment->removeReaction($existing);
            $this->entityManager->remove($existing);
        } else {
            $existing->type = $type;
        }

        $this->entityManager->flush();
    }

    public function withdraw(
        MeetingDocumentComment $comment,
        MeetingDocument $document,
        User $actor,
    ): void {
        $this->assertCommentInDocument(
            $document,
            $comment,
        );
        $this->assertModerationOpen($document);

        if ($comment->getAuthor()?->lidnr !== $actor->member->lidnr) {
            throw new DomainException('Only the author can withdraw this comment.');
        }

        if (
            null !== $comment->getRemovalKind()
            && MeetingDocumentCommentRemovalKind::Withdrawn !== $comment->getRemovalKind()
        ) {
            throw new DomainException('A comment removed by the board cannot be withdrawn.');
        }

        $comment->withdraw($actor);
        $this->entityManager->flush();
    }

    public function removeByBoard(
        MeetingDocumentComment $comment,
        MeetingDocument $document,
        User $actor,
        MeetingDocumentCommentRemovalReason $reason,
        ?string $reasonText,
    ): void {
        $this->assertCommentInDocument(
            $document,
            $comment,
        );
        $this->assertModerationOpen($document);

        $reasonText = null === $reasonText
            ? null
            : trim($reasonText);

        if (
            MeetingDocumentCommentRemovalReason::Other === $reason
            && (
                null === $reasonText
                || '' === $reasonText
            )
        ) {
            throw new DomainException('An other reason needs an explanation.');
        }

        $comment->removeByBoard(
            $actor,
            $reason,
            '' === $reasonText ? null : $reasonText,
        );
        $this->entityManager->flush();
    }

    public function restore(
        MeetingDocumentComment $comment,
        MeetingDocument $document,
        User $actor,
    ): void {
        $kind = $comment->getRemovalKind();

        if (null === $kind) {
            return;
        }

        $this->assertCommentInDocument(
            $document,
            $comment,
        );
        $this->assertModerationOpen($document);

        if (
            MeetingDocumentCommentRemovalKind::Withdrawn === $kind
            && $comment->getAuthor()?->lidnr !== $actor->member->lidnr
        ) {
            throw new DomainException('Only the author can undo a withdrawal.');
        }

        $comment->restore();
        $this->entityManager->flush();
    }

    public function setThreadLocked(
        MeetingDocumentComment $comment,
        MeetingDocument $document,
        bool $locked,
        User $actor,
    ): void {
        $this->assertCommentInDocument(
            $document,
            $comment,
        );

        while (null !== $comment->getParent()) {
            $comment = $comment->getParent();
        }

        if ($comment->isRemoved()) {
            throw new ThreadLocked();
        }

        $this->assertModerationOpen($document);

        if ($comment->isLocked() === $locked) {
            return;
        }

        if ($locked) {
            $comment->lock($actor);
        } else {
            $comment->unlock();
        }

        $document = $comment->getPostedUnder();
        if (null !== $document) {
            $this->activityLogger->log(
                $actor,
                $document->meeting,
                $locked
                    ? MeetingActivityVerbs::CommentThreadLocked
                    : MeetingActivityVerbs::CommentThreadUnlocked,
                $comment->documentName,
            );
        }

        $this->entityManager->flush();
    }

    public function isOpen(MeetingDocument $document): bool
    {
        return $document->isDiscussionOpen(new DateTimeImmutable());
    }

    private function assertOpen(MeetingDocument $document): void
    {
        if (!$this->isOpen($document)) {
            throw new DiscussionClosed();
        }
    }

    /**
     * A graduate attends the meeting as a listener, so may not post a comment or a reaction.
     */
    private function assertMaySpeak(Member $member): void
    {
        if (!$member->type->isFormalMember()) {
            throw new CannotSpeak();
        }
    }

    /**
     * Withdrawing, removing and restoring are part of the discussion, so they stop when the discussion closes.
     */
    private function assertModerationOpen(MeetingDocument $document): void
    {
        if (!$document->isDiscussionOpen(new DateTimeImmutable())) {
            throw new DiscussionClosed();
        }
    }

    private function assertCommentInDocument(
        MeetingDocument $document,
        MeetingDocumentComment $comment,
    ): void {
        if (
            $comment->getSeries() !== $document->series
            || $comment->getPostedUnder()?->id !== $document->id
        ) {
            throw new DomainException('That comment belongs to another document.');
        }
    }
}
