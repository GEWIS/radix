<?php

declare(strict_types=1);

namespace App\Controller\Association;

use App\Attribute\User\Replayable;
use App\Entity\Application\Enums\AlertTypes;
use App\Entity\Association\Enums\MeetingDocumentCommentRemovalKind;
use App\Entity\Association\Enums\MeetingDocumentCommentRemovalReason;
use App\Entity\Association\MeetingDocument;
use App\Entity\Association\MeetingDocumentComment;
use App\Entity\Register\Enums\MeetingTypes;
use App\Entity\User\Enums\UserRoles;
use App\Entity\User\User;
use App\Exception\Association\DiscussionClosed;
use App\Security\User\SudoVoter;
use App\Service\Association\MeetingDocumentDiscussionService;
use DomainException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

use function strtoupper;
use function trim;

#[IsGranted(
    attribute: UserRoles::User->value,
    message: 'You are not allowed to view meetings.',
)]
#[Route(
    path: '/meetings/{type}/{number}/documents/{document}',
    name: 'meetings/document_discussion',
    requirements: [
        'type' => 'gmm|bm|cm|virt',
        'number' => '\d+',
        'document' => '\d+',
        'comment' => '\d+',
    ],
)]
class MeetingDocumentDiscussionController extends AbstractController
{
    public function __construct(
        private readonly MeetingDocumentDiscussionService $discussionService,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: '/discussion',
        name: '',
        methods: ['GET'],
    )]
    public function discussion(
        string $type,
        int $number,
        MeetingDocument $document,
    ): Response {
        $this->assertDocumentInRoute(
            $type,
            $number,
            $document,
        );

        return $this->render(
            'association/meetings/discussion.html.twig',
            [
                'document' => $document,
                'meeting' => $document->meeting,
            ],
        );
    }

    #[Route(
        path: '/discussion/{comment}/withdraw',
        name: '_comment_withdraw',
        methods: ['POST'],
    )]
    #[IsCsrfTokenValid(
        id: new Expression('"meeting_document_comment_withdraw-" ~ args["comment"].id'),
        tokenKey: '_csrf_token',
    )]
    public function withdraw(
        string $type,
        int $number,
        MeetingDocument $document,
        MeetingDocumentComment $comment,
        #[CurrentUser]
        User $user,
    ): Response {
        $this->assertDocumentInRoute(
            $type,
            $number,
            $document,
        );
        $this->assertCommentInDocument(
            $document,
            $comment,
        );

        try {
            $this->discussionService->withdraw(
                $comment,
                $document,
                $user,
            );
            $this->addFlash(
                AlertTypes::Success->value,
                $this->translator->trans('The comment was withdrawn.'),
            );
        } catch (DiscussionClosed) {
            $this->addFlash(
                AlertTypes::Danger->value,
                $this->translator->trans('This discussion is closed.'),
            );
        } catch (DomainException) {
            $this->addFlash(
                AlertTypes::Danger->value,
                $this->translator->trans('You cannot withdraw this comment.'),
            );
        }

        return $this->backToDiscussion(
            $document,
            $comment,
        );
    }

    #[Replayable]
    #[Route(
        path: '/discussion/{comment}/remove',
        name: '_comment_remove',
        methods: ['POST'],
    )]
    #[IsCsrfTokenValid(
        id: new Expression('"meeting_document_comment_remove-" ~ args["comment"].id'),
        tokenKey: '_csrf_token',
    )]
    public function remove(
        Request $request,
        string $type,
        int $number,
        MeetingDocument $document,
        MeetingDocumentComment $comment,
        #[CurrentUser]
        User $user,
    ): Response {
        $this->denyAccessUnlessGranted(UserRoles::Board->value);
        // The board seat is checked first: a member without one cannot resolve a sudo refusal, and sending them
        // to the confirmation page would accomplish nothing.
        $this->denyAccessUnlessGranted(SudoVoter::ATTRIBUTE);
        $this->assertDocumentInRoute(
            $type,
            $number,
            $document,
        );
        $this->assertCommentInDocument(
            $document,
            $comment,
        );

        $reason = MeetingDocumentCommentRemovalReason::tryFrom($request->request->getString('reason'));
        if (null === $reason) {
            $this->addFlash(
                AlertTypes::Danger->value,
                $this->translator->trans('Choose a reason before removing the comment.'),
            );

            return $this->backToDiscussion(
                $document,
                $comment,
            );
        }

        try {
            $this->discussionService->removeByBoard(
                $comment,
                $document,
                $user,
                $reason,
                trim($request->request->getString('reasonText')),
            );
            $this->addFlash(
                AlertTypes::Success->value,
                $this->translator->trans('The comment was removed.'),
            );
        } catch (DiscussionClosed) {
            $this->addFlash(
                AlertTypes::Danger->value,
                $this->translator->trans('This discussion is closed.'),
            );
        } catch (DomainException) {
            $this->addFlash(
                AlertTypes::Danger->value,
                $this->translator->trans('The comment could not be removed.'),
            );
        }

        return $this->backToDiscussion(
            $document,
            $comment,
        );
    }

    #[Replayable]
    #[Route(
        path: '/discussion/{comment}/restore',
        name: '_comment_restore',
        methods: ['POST'],
    )]
    #[IsCsrfTokenValid(
        id: new Expression('"meeting_document_comment_restore-" ~ args["comment"].id'),
        tokenKey: '_csrf_token',
    )]
    public function restore(
        string $type,
        int $number,
        MeetingDocument $document,
        MeetingDocumentComment $comment,
        #[CurrentUser]
        User $user,
    ): Response {
        $this->assertDocumentInRoute(
            $type,
            $number,
            $document,
        );
        $this->assertCommentInDocument(
            $document,
            $comment,
        );

        $kind = $comment->getRemovalKind();
        if (null === $kind) {
            return $this->backToDiscussion(
                $document,
                $comment,
            );
        }

        if (MeetingDocumentCommentRemovalKind::RemovedByBoard === $kind) {
            $this->denyAccessUnlessGranted(UserRoles::Board->value);
            $this->denyAccessUnlessGranted(SudoVoter::ATTRIBUTE);
        }

        try {
            $this->discussionService->restore(
                $comment,
                $document,
                $user,
            );
            $this->addFlash(
                AlertTypes::Success->value,
                $this->translator->trans('The comment was restored.'),
            );
        } catch (DiscussionClosed) {
            $this->addFlash(
                AlertTypes::Danger->value,
                $this->translator->trans('This discussion is closed.'),
            );
        } catch (DomainException) {
            $this->addFlash(
                AlertTypes::Danger->value,
                $this->translator->trans('You cannot restore this comment.'),
            );
        }

        return $this->backToDiscussion(
            $document,
            $comment,
        );
    }

    private function assertDocumentInRoute(
        string $type,
        int $number,
        MeetingDocument $document,
    ): void {
        $expected = MeetingTypes::tryFromSearch(strtoupper($type));

        if (
            $document->meeting->type !== $expected
            || $document->meeting->number !== $number
        ) {
            throw $this->createNotFoundException();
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
            throw $this->createNotFoundException();
        }
    }

    private function backToDiscussion(
        MeetingDocument $document,
        MeetingDocumentComment $comment,
    ): Response {
        return $this->redirectToRoute(
            'meetings/document_discussion',
            [
                'type' => $document->meeting->type->urlToken(),
                'number' => $document->meeting->number,
                'document' => $document->id,
                '_fragment' => 'comment-' . $comment->id,
            ],
            Response::HTTP_SEE_OTHER,
        );
    }
}
