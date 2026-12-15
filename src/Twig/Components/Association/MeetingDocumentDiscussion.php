<?php

declare(strict_types=1);

namespace App\Twig\Components\Association;

use App\Entity\Association\Enums\MeetingDocumentCommentReactionType;
use App\Entity\Association\MeetingDocument;
use App\Entity\Association\MeetingDocumentComment;
use App\Entity\User\Enums\UserRoles;
use App\Entity\User\User;
use App\Exception\Association\CannotSpeak;
use App\Exception\Association\DiscussionClosed;
use App\Exception\Association\ThreadLocked;
use App\Repository\Association\MeetingDocumentCommentRepository;
use App\Security\User\SudoVoter;
use App\Service\Association\MeetingDocumentDiscussionService;
use App\Twig\Components\Application\CommentThreadTrait;
use App\ViewModel\Association\MeetingDocumentPreviousDiscussion;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use DomainException;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactory;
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
 * The discussion of one meeting document. The thread belongs to the document's series, so its comments remain when
 * the document is added to a later meeting; the opening and closing rules come from the meeting being viewed.
 *
 * Unlike poll comments, a comment is posted under the member's real name. The board can remove a comment with a
 * reason, a member can withdraw their own, and neither action deletes the body: the board still sees it and can
 * restore it.
 */
#[AsLiveComponent(
    name: 'Association:MeetingDocumentDiscussion',
    template: 'components/Association/MeetingDocumentDiscussion.html.twig',
)]
#[IsGranted(UserRoles::User->value)]
final class MeetingDocumentDiscussion
{
    use CommentThreadTrait;
    use ComponentToolsTrait;
    use DefaultActionTrait;

    #[LiveProp]
    public MeetingDocument $document;

    #[LiveProp(writable: true)]
    public string $content = '';

    private bool $threadPrimed = false;

    public function __construct(
        private readonly Security $security,
        private readonly MeetingDocumentDiscussionService $discussionService,
        private readonly MeetingDocumentCommentRepository $commentRepository,
        private readonly TranslatorInterface $translator,
        private readonly UrlGeneratorInterface $urlGenerator,
        #[Autowire(service: 'limiter.meeting_document_comment')]
        private readonly RateLimiterFactory $commentLimiter,
        #[Autowire(service: 'limiter.meeting_document_reaction')]
        private readonly RateLimiterFactory $reactionLimiter,
    ) {
    }

    #[LiveAction]
    public function post(): void
    {
        $content = trim($this->content);

        if (!$this->validateBody($content)) {
            return;
        }

        if (!$this->writeAllowed(null)) {
            return;
        }

        if (!$this->consumeCommentLimit()) {
            return;
        }

        try {
            $this->discussionService->post(
                $this->document,
                $this->currentMember(),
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
    public function reply(#[LiveArg]
    int $comment,): void
    {
        $content = trim($this->replyContent);

        if (!$this->validateBody($content)) {
            return;
        }

        $subject = $this->findComment($comment);

        if (!$this->writeAllowed($subject)) {
            return;
        }

        if (!$this->consumeCommentLimit()) {
            return;
        }

        try {
            $this->discussionService->post(
                $this->document,
                $this->currentMember(),
                $content,
                $subject,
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

        if (!$this->writeAllowed($subject)) {
            return null;
        }

        if (!$this->consumeReactionLimit()) {
            return null;
        }

        try {
            $this->discussionService->toggleReaction(
                $this->document,
                $subject,
                $this->currentMember(),
                $reaction,
            );
        } catch (UniqueConstraintViolationException) {
            return $this->redirectAfterReactionRace();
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
        $this->assertAccess();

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

    public function threadLocked(MeetingDocumentComment $comment): bool
    {
        return $comment->isThreadLocked();
    }

    /**
     * The lock action needs a board seat and a sudo grant, but the component is member-facing: a live component is
     * served under `/_components`, outside the addresses the administration's enforcement covers, so the check
     * happens here. {@see \App\Security\User\SudoComponents} covers every user of RequiresBoardWithSudoTrait and
     * would extend a sudo grant on member writes such as posting or reacting, so this component does not use it.
     */
    private function assertAccess(): void
    {
        if (!$this->security->isGranted(UserRoles::Board->value)) {
            throw new AccessDeniedException();
        }

        $accessDecision = $this->security->getAccessDecision(SudoVoter::ATTRIBUTE);
        if ($accessDecision->isGranted) {
            return;
        }

        // A user whose grant expired can resolve the refusal by confirming a password; the attribute marks that
        // case for the re-authentication flow.
        $refused = new AccessDeniedException('This part of the site is behind sudo.');
        $refused->setAttributes(SudoVoter::ATTRIBUTE);
        $refused->setAccessDecision($accessDecision);

        throw $refused;
    }

    private function validateBody(string $body): bool
    {
        if (
            '' === $body
            || mb_strlen($body) > MeetingDocumentComment::MAX_BODY_LENGTH
        ) {
            $this->problem = $this->translator->trans(
                'Write a comment of at most %limit% characters.',
                [
                    '%limit%' => MeetingDocumentComment::MAX_BODY_LENGTH,
                ],
            );

            return false;
        }

        return true;
    }

    /**
     * The states the service would refuse a write for, checked before the rate limit is consumed: a refused
     * attempt should not spend the member's quota. The service re-checks all of them, so this is about quota,
     * not access.
     */
    private function writeAllowed(?MeetingDocumentComment $subject): bool
    {
        if (!$this->isOpen()) {
            $this->problem = $this->translator->trans('This discussion is closed.');

            return false;
        }

        if (!$this->canSpeak()) {
            $this->problem = $this->translator->trans(
                'You can attend this meeting as a listener, but not take part in the discussion.',
            );

            return false;
        }

        if (
            null !== $subject
            && $subject->isThreadLocked()
        ) {
            $this->problem = $this->translator->trans('This thread is locked.');

            return false;
        }

        return true;
    }

    /**
     * A comment id outside this document's series is treated as an attempt to use another thread.
     */
    private function findComment(int $comment): MeetingDocumentComment
    {
        $this->loadThread();

        foreach ($this->document->series->getComments() as $candidate) {
            if ($candidate->id !== $comment) {
                continue;
            }

            return $candidate;
        }

        throw new AccessDeniedException();
    }

    private function consumeCommentLimit(): bool
    {
        $limit = $this->commentLimiter->create(
            (string) $this->currentMember()->lidnr,
        )->consume();

        if (!$limit->isAccepted()) {
            $this->problem = $this->translator->trans(
                'You have posted a lot of comments recently; please try again later.',
            );

            return false;
        }

        return true;
    }

    private function consumeReactionLimit(): bool
    {
        $limit = $this->reactionLimiter->create(
            (string) $this->currentMember()->lidnr,
        )->consume();

        if (!$limit->isAccepted()) {
            $this->problem = $this->translator->trans(
                'You have reacted to a lot of comments recently; please try again later.',
            );

            return false;
        }

        return true;
    }

    /**
     * @return array{0: string, 1: array<array-key, mixed>}
     */
    protected function threadRoute(): array
    {
        return [
            'meetings/document_discussion',
            [
                'type' => $this->document->meeting->type->urlToken(),
                'number' => $this->document->meeting->number,
                'document' => $this->document->id,
            ],
        ];
    }

    private function currentUser(): User
    {
        $user = $this->security->getUser();
        assert($user instanceof User);

        return $user;
    }
}
