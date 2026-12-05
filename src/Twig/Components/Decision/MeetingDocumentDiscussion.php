<?php

declare(strict_types=1);

namespace App\Twig\Components\Decision;

use App\Attribute\Application\ReadOnlySafe;
use App\Entity\Decision\Enums\MeetingDocumentCommentReactionType;
use App\Entity\Decision\MeetingDocument;
use App\Entity\Decision\MeetingDocumentComment;
use App\Entity\Decision\Member;
use App\Entity\User\Enums\UserRoles;
use App\Entity\User\User;
use App\Exception\Decision\CannotSpeak;
use App\Exception\Decision\DiscussionClosed;
use App\Exception\Decision\ThreadLocked;
use App\Repository\Decision\MeetingDocumentCommentRepository;
use App\Service\Decision\MeetingDocumentDiscussionService;
use App\ViewModel\Decision\MeetingDocumentPreviousDiscussion;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use DomainException;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveArg;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\ComponentToolsTrait;
use Symfony\UX\LiveComponent\DefaultActionTrait;

use function assert;
use function mb_strlen;
use function trim;
use function usort;

/**
 * The discussion underneath one meeting document. The thread belongs to the document's series, so a document added to
 * a later meeting still shows its comments; the opening and closing rules come from the meeting being viewed.
 *
 * Unlike poll comments, a comment is signed with the member's real name. The board can remove a comment with a reason,
 * a member can withdraw their own, and neither action deletes the body: the board still sees it and can restore it.
 */
#[AsLiveComponent(
    name: 'Decision:MeetingDocumentDiscussion',
    template: 'components/Decision/MeetingDocumentDiscussion.html.twig',
)]
#[IsGranted(UserRoles::User->value)]
final class MeetingDocumentDiscussion
{
    use ComponentToolsTrait;
    use DefaultActionTrait;

    #[LiveProp]
    public MeetingDocument $document;

    #[LiveProp(writable: true)]
    public string $content = '';

    #[LiveProp(writable: true)]
    public ?int $replyTo = null;

    #[LiveProp(writable: true)]
    public string $replyContent = '';

    /**
     * The comment whose replies are opened by the server rather than by the reader.
     */
    #[LiveProp]
    public ?int $expanded = null;

    /** Component-local, transient: what went wrong, shown on the render right after an action. */
    public ?string $problem = null;

    private bool $threadPrimed = false;

    public function __construct(
        private readonly Security $security,
        private readonly MeetingDocumentDiscussionService $discussionService,
        private readonly MeetingDocumentCommentRepository $commentRepository,
        private readonly TranslatorInterface $translator,
        private readonly UrlGeneratorInterface $urlGenerator,
    ) {
    }

    #[LiveAction]
    public function post(): void
    {
        $content = trim($this->content);

        if (!$this->validateBody($content)) {
            return;
        }

        try {
            $this->discussionService->post(
                $this->document,
                $this->currentMember(),
                $this->currentUser(),
                $content,
            );
        } catch (CannotSpeak) {
            $this->problem = $this->translator->trans(
                'You can attend this meeting as a listener, but not take part in the discussion.',
            );

            return;
        } catch (DiscussionClosed) {
            $this->problem = $this->translator->trans('This discussion is closed.');

            return;
        } catch (DomainException) {
            $this->problem = $this->translator->trans('This comment could not be posted.');

            return;
        }

        $this->content = '';
        $this->clearEditors('meeting-document-comment:posted');
    }

    #[LiveAction]
    #[ReadOnlySafe]
    public function startReply(#[LiveArg]
    int $comment,): void
    {
        $this->replyTo = $comment;
        $this->replyContent = '';
    }

    #[LiveAction]
    #[ReadOnlySafe]
    public function cancelReply(): void
    {
        $this->replyTo = null;
        $this->replyContent = '';
    }

    #[LiveAction]
    public function reply(#[LiveArg]
    int $comment,): void
    {
        $content = trim($this->replyContent);

        if (!$this->validateBody($content)) {
            return;
        }

        try {
            $this->discussionService->post(
                $this->document,
                $this->currentMember(),
                $this->currentUser(),
                $content,
                $this->findComment($comment),
            );
        } catch (CannotSpeak) {
            $this->problem = $this->translator->trans(
                'You can attend this meeting as a listener, but not take part in the discussion.',
            );

            return;
        } catch (DiscussionClosed) {
            $this->problem = $this->translator->trans('This discussion is closed.');

            return;
        } catch (ThreadLocked) {
            $this->problem = $this->translator->trans('This thread is locked.');

            return;
        } catch (DomainException) {
            $this->problem = $this->translator->trans('This reply could not be posted.');

            return;
        }

        $this->replyTo = null;
        $this->replyContent = '';
        $this->expanded = $comment;
        $this->clearEditors('meeting-document-reply:posted');
    }

    #[LiveAction]
    public function react(
        #[LiveArg]
        int $comment,
        #[LiveArg]
        string $type,
    ): ?Response {
        $reaction = MeetingDocumentCommentReactionType::tryFrom($type);
        if (null === $reaction) {
            throw new AccessDeniedException();
        }

        $subject = $this->findComment($comment);

        try {
            $this->discussionService->toggleReaction(
                $this->document,
                $subject,
                $this->currentMember(),
                $reaction,
            );
        } catch (UniqueConstraintViolationException) {
            // Another tab added a reaction before this request saved its own. The entity manager is closed, so
            // reload the page instead of rendering the thread from it.
            return new RedirectResponse($this->urlGenerator->generate(
                'meetings/document_discussion',
                [
                    'type' => $this->document->meeting->type->urlToken(),
                    'number' => $this->document->meeting->number,
                    'document' => $this->document->id,
                ],
            ));
        } catch (CannotSpeak) {
            $this->problem = $this->translator->trans(
                'You can attend this meeting as a listener, but not take part in the discussion.',
            );
        } catch (DiscussionClosed) {
            $this->problem = $this->translator->trans('This discussion is closed.');
        } catch (ThreadLocked) {
            $this->problem = $this->translator->trans('This thread is locked.');
        } catch (DomainException) {
            $this->problem = $this->translator->trans('That reaction could not be saved.');
        }

        return null;
    }

    #[LiveAction]
    public function toggleThreadLock(#[LiveArg]
    int $comment,): void
    {
        if (!$this->isBoard()) {
            throw new AccessDeniedException();
        }

        $subject = $this->findComment($comment);

        try {
            $this->discussionService->setThreadLocked(
                $subject,
                $this->document,
                !$subject->isThreadLocked(),
                $this->currentUser(),
            );
        } catch (DiscussionClosed) {
            $this->problem = $this->translator->trans('This discussion is closed.');
        } catch (DomainException) {
            $this->problem = $this->translator->trans('This thread could not be locked.');
        }
    }

    /**
     * The thread written about this meeting's appearance of the document.
     *
     * @return list<MeetingDocumentComment>
     */
    public function currentComments(): array
    {
        $this->loadThread();
        $comments = [];

        foreach ($this->document->series->getComments() as $comment) {
            if (
                null !== $comment->getParent()
                || $comment->getPostedUnder()?->id !== $this->document->id
            ) {
                continue;
            }

            $comments[] = $comment;
        }

        return $comments;
    }

    /**
     * The parts of the thread written about earlier meetings, newest meeting first.
     *
     * @return list<MeetingDocumentPreviousDiscussion>
     */
    public function previousDiscussions(): array
    {
        $this->loadThread();
        $groups = [];

        foreach ($this->document->series->getComments() as $comment) {
            $appearance = $comment->getPostedUnder();

            if (
                null !== $comment->getParent()
                || null === $appearance
                || $appearance->id === $this->document->id
            ) {
                continue;
            }

            $key = (int) $appearance->id;
            $groups[$key] ??= [
                'document' => $appearance,
                'comments' => [],
            ];
            $groups[$key]['comments'][] = $comment;
        }

        $discussions = [];
        foreach ($groups as $group) {
            $discussions[] = new MeetingDocumentPreviousDiscussion(
                $group['document'],
                $group['comments'],
            );
        }

        usort(
            $discussions,
            static fn (
                MeetingDocumentPreviousDiscussion $a,
                MeetingDocumentPreviousDiscussion $b,
            ): int => $b->document->meeting->date <=> $a->document->meeting->date,
        );

        return $discussions;
    }

    private function loadThread(): void
    {
        if ($this->threadPrimed) {
            return;
        }

        $this->commentRepository->primeThread($this->document->series);
        $this->threadPrimed = true;
    }

    /**
     * @return list<MeetingDocumentCommentReactionType>
     */
    public function reactionTypes(): array
    {
        return MeetingDocumentCommentReactionType::cases();
    }

    public function myReaction(MeetingDocumentComment $comment): ?MeetingDocumentCommentReactionType
    {
        return $comment->getReactionOf($this->currentMember());
    }

    public function isOpen(): bool
    {
        return $this->discussionService->isOpen($this->document);
    }

    public function isBoard(): bool
    {
        return $this->security->isGranted(UserRoles::Board->value);
    }

    public function canSpeak(): bool
    {
        return $this->currentMember()->type->isFormalMember();
    }

    public function currentUserIsAuthor(MeetingDocumentComment $comment): bool
    {
        return $comment->getAuthor()?->lidnr === $this->currentMember()->lidnr;
    }

    /**
     * A comment written about a version other than the latest one may no longer describe the document. The check uses
     * the appearance the comment was posted under, so it stays correct when the thread spans meetings.
     */
    public function isOlderVersion(MeetingDocumentComment $comment): bool
    {
        $latest = $comment->getPostedUnder()?->getLatestVersion();

        return null !== $latest
            && null !== $comment->postedUnderVersionLabel
            && $comment->postedUnderVersionLabel !== $latest->versionLabel;
    }

    public function isModerationOpen(): bool
    {
        return $this->isOpen();
    }

    public function threadLocked(MeetingDocumentComment $comment): bool
    {
        return $comment->isThreadLocked();
    }

    /**
     * A re-render does not touch the editor inside `data-live-ignore`, so clearing the bound property does not clear
     * the box. The browser event makes the editor clear its own content.
     */
    private function clearEditors(string $event): void
    {
        $this->dispatchBrowserEvent($event);
    }

    private function validateBody(string $body): bool
    {
        if (
            '' === $body
            || mb_strlen($body) > MeetingDocumentComment::MAX_BODY_LENGTH
        ) {
            $this->problem = $this->translator->trans('Write a comment of at most 5000 characters.');

            return false;
        }

        return true;
    }

    /**
     * A comment id outside this document's series is treated as an attempt to use another thread.
     */
    private function findComment(int $comment): MeetingDocumentComment
    {
        foreach ($this->document->series->getComments() as $candidate) {
            if ($candidate->id !== $comment) {
                continue;
            }

            return $candidate;
        }

        throw new AccessDeniedException();
    }

    private function currentUser(): User
    {
        $user = $this->security->getUser();
        assert($user instanceof User);

        return $user;
    }

    private function currentMember(): Member
    {
        return $this->currentUser()->member;
    }
}
