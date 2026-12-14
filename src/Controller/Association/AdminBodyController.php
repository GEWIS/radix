<?php

declare(strict_types=1);

namespace App\Controller\Association;

use App\Attribute\User\Replayable;
use App\Controller\Application\AbstractRevisionController;
use App\Controller\Application\HandlesFormFlowTrait;
use App\Controller\Application\HoldsEditLockTrait;
use App\Entity\Application\Enums\AlertTypes;
use App\Entity\Application\Enums\ReviseRefusal;
use App\Entity\Association\Body;
use App\Entity\Association\BodyInformation;
use App\Entity\Association\SubDecision\FoundationReference;
use App\Entity\Association\SubDecision\Installation;
use App\Entity\User\Enums\UserRoles;
use App\Entity\User\User;
use App\Form\Association\BodyPage\BodyPageData;
use App\Form\Association\BodyPage\BodyPageFlowType;
use App\Repository\Association\BodyInformationRevisionCommentRepository;
use App\Repository\Association\BodyLabelRepository;
use App\Security\Application\RevisionVoter;
use App\Service\Association\BodyImageUploadService;
use App\Service\Association\BodyPageService;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;
use Symfony\Component\Security\Http\Attribute\IsGranted;

use function array_filter;
use function array_map;
use function assert;

/**
 * Where a body writes its own page. A body never edits what is on the website: it works on a draft, submits it, and the
 * board decides, which is what {@see AdminBodyApprovalController} is for.
 *
 * Which bodies a member may write for is the bodies they are installed in, and the board may write for all of them.
 * That is decided by the voter rather than this controller, because the page names the body it belongs to and the
 * voter already reads body membership from it.
 */
#[IsGranted(
    attribute: new Expression(
        'is_granted("' . UserRoles::ActiveMember->value . '") or is_granted("' . UserRoles::Board->value . '")',
    ),
    message: 'You are not allowed to administer bodies.',
)]
#[Route(
    path: '/admin/bodies',
    name: 'admin/bodies/',
)]
class AdminBodyController extends AbstractRevisionController
{
    use HandlesFormFlowTrait;
    use HoldsEditLockTrait;

    public function __construct(
        private readonly BodyInformationRevisionCommentRepository $commentRepository,
        private readonly BodyImageUploadService $imageUploadService,
        private readonly BodyPageService $bodyPageService,
        private readonly BodyLabelRepository $labelRepository,
    ) {
    }

    /**
     * The bodies this member may write for, with what is happening to each page.
     */
    #[Route(
        path: '',
        name: 'index',
    )]
    public function index(): Response
    {
        // The table itself is `Association:Admin:BodyPageOverview`, which pages over the bodies on its own.
        return $this->render('association/admin/bodies/index.html.twig');
    }

    /**
     * The page as it stands, with whatever the body may do to it next. A body with no page at all is offered the chance
     * to start one.
     */
    #[Route(
        path: '/{body}',
        name: 'view',
        requirements: ['body' => '\d+'],
    )]
    public function view(Body $body): Response
    {
        $page = $body->bodyInformation;
        // A register administrator comes here for the body's composition rather than for its page, so the page's own
        // permissions decide what they are shown of it rather than whether they are let in at all.
        $register = $this->isGranted(UserRoles::RegisterReadOnly->value);

        if (null !== $page) {
            if (
                !$register
                && !$this->isGranted(
                    RevisionVoter::VIEW,
                    $page,
                )
            ) {
                throw $this->createAccessDeniedException('You are not allowed to read this body\'s page.');
            }
        } elseif (
            !$register
            && !$this->mayStartAPage($body)
        ) {
            throw $this->createAccessDeniedException('You are not allowed to write this body\'s page.');
        }

        return $this->render(
            'association/admin/bodies/view.html.twig',
            [
                'body' => $body,
                // Never 'page': the base layout treats a defined `page` as a custom page and builds an hreflang link
                // out of it.
                'information' => $page,
                'revision' => $page?->getCurrentRevision(),
                'comments' => null === $page
                    ? []
                    : $this->commentRepository->findThreadForBodyInformation($page),
                // The page half is only shown to a member who may write it; a register reader who may not still sees
                // the composition below it.
                'showsPage' => null === $page
                    ? $this->mayStartAPage($body)
                    : $this->isGranted(
                        RevisionVoter::VIEW,
                        $page,
                    ),
                ...($register
                    ? [
                        'foundation' => $body->foundation,
                        // A foundation is referenced by discharges and abrogations as well; only installations say
                        // who is in it.
                        'installations' => array_filter(
                            $body->foundation->getReferences()->toArray(),
                            static fn (FoundationReference $reference): bool => $reference instanceof Installation,
                        ),
                    ]
                    : []),
            ],
        );
    }

    #[Replayable]
    #[Route(
        path: '/{body}/edit',
        name: 'edit',
        requirements: ['body' => '\d+'],
        methods: [
            'GET',
            'POST',
        ],
    )]
    public function edit(
        Request $request,
        Body $body,
        #[CurrentUser]
        User $user,
    ): Response {
        $page = $this->pageToEdit(
            $body,
            $user,
        );
        $draft = $page->getCurrentRevision();

        if (
            null === $draft
            || !$draft->getStatus()->isEditableByAuthor()
        ) {
            $this->addFlash(
                AlertTypes::Warning->value,
                $this->translator->trans('This page is not a draft right now. Revise it to start a new one.'),
            );

            return $this->redirectToRoute(
                'admin/bodies/view',
                ['body' => $body->id],
            );
        }

        if (
            null === $this->editLockService->acquire(
                $page,
                $user,
            )
        ) {
            return $this->render(
                'association/admin/bodies/edit-locked.html.twig',
                [
                    'body' => $body,
                    'lock' => $this->editLockService->blockingLock(
                        $page,
                        $user,
                    ),
                ],
            );
        }

        $run = $this->flowRun($request);

        if ($run instanceof RedirectResponse) {
            return $run;
        }

        $flow = $this->createFlow(
            BodyPageFlowType::class,
            BodyPageData::fromRevision($draft),
            [
                'flow_key' => $run,
                'labels_enabled' => $body->type->allowsLabels(),
            ],
        );
        $flow->handleRequest($request);

        if (!$flow->isFinished()) {
            // Reading the step form is what acts on the clicked button and so moves the flow on, which has to
            // happen before it is asked whether the step was handed in. Not on the finished path: the handler of
            // the finish button clears the flow, and what was entered is still read there.
            $form = $flow->getStepForm();

            if ($this->stepWasHandedIn($flow)) {
                return $this->redirectToRoute(
                    'admin/bodies/edit',
                    [
                        'body' => $body->id,
                        self::FLOW_RUN => $run,
                    ],
                );
            }

            $this->flashRejectedStep(
                $flow,
                $this->translator,
            );

            return $this->render(
                'association/admin/bodies/edit.html.twig',
                [
                    'form' => $form,
                    'body' => $body,
                    'information' => $page,
                    'revision' => $draft,
                    // The picker limits the frame to a minimum width of the original, which it cannot read from the
                    // rendition it draws on.
                    'bannerSourceWidth' => $this->imageUploadService->sourceWidth($draft->bannerSource),
                    'logoSourceWidth' => $this->imageUploadService->sourceWidth($draft->logoSource),
                ],
            );
        }

        $data = $flow->getData();
        assert($data instanceof BodyPageData);
        $data->applyTo($draft);

        // Labels are the committees' own. Without the picker the data object still carries the ids the revision
        // has, and applying them would churn the association for nothing, so a body of another kind keeps its
        // revision as it stands.
        if ($body->type->allowsLabels()) {
            $wanted = array_filter(array_map(
                $this->labelRepository->find(...),
                $data->labelIds,
            ));

            $draft->removeLabels($draft->getLabels()->toArray());
            $draft->addLabels($wanted);
        }

        $images = $flow->get(BodyPageData::STEP_IMAGES);
        $banner = $images->get('bannerFile')->getData();
        $logo = $images->get('logoFile')->getData();

        $stored = $this->bodyPageService->applyImages(
            $draft,
            $banner instanceof UploadedFile ? $banner : null,
            $logo instanceof UploadedFile ? $logo : null,
            $images->get('bannerCropData')->getData(),
            $images->get('logoCropData')->getData(),
        );

        $this->bodyPageService->saveDraft(
            $page,
            $draft,
            $user,
        );
        $flow->reset();

        // The text is saved either way, so what went wrong is reported rather than hidden behind the usual reassurance:
        // a body that is notified its page is saved would submit it for review with the old image still on it.
        if ($stored) {
            $this->addFlash(
                AlertTypes::Success->value,
                $this->translator->trans('Your changes are saved. Submit them for review when you are ready.'),
            );
        } else {
            $this->addFlash(
                AlertTypes::Warning->value,
                $this->translator->trans(
                    'Your changes are saved, but an image could not be stored. Try uploading it again.',
                ),
            );
        }

        return $this->redirectToRoute(
            'admin/bodies/view',
            ['body' => $body->id],
        );
    }

    #[Route(
        path: '/{body}/edit/ping',
        name: 'edit_ping',
        requirements: ['body' => '\d+'],
        methods: ['POST'],
    )]
    #[IsCsrfTokenValid(
        id: 'body_edit_lock',
        tokenKey: '_csrf_token',
    )]
    public function editPing(
        Body $body,
        #[CurrentUser]
        User $user,
    ): JsonResponse {
        $page = $body->bodyInformation;
        if (null === $page) {
            throw $this->createNotFoundException();
        }

        return $this->pingLock(
            $page,
            $user,
        );
    }

    #[Route(
        path: '/{body}/edit/release',
        name: 'edit_release',
        requirements: ['body' => '\d+'],
        methods: ['POST'],
    )]
    #[IsCsrfTokenValid(
        id: 'body_edit_lock',
        tokenKey: '_csrf_token',
    )]
    public function editRelease(
        Body $body,
        #[CurrentUser]
        User $user,
    ): JsonResponse {
        $page = $body->bodyInformation;
        if (null === $page) {
            throw $this->createNotFoundException();
        }

        return $this->releaseLock(
            $page,
            $user,
        );
    }

    /**
     * Start a fresh draft from the current revision, which is the only way to change something the board has already
     * decided on.
     */
    #[Route(
        path: '/{body}/revise',
        name: 'revise',
        requirements: ['body' => '\d+'],
        methods: ['POST'],
    )]
    #[IsCsrfTokenValid(
        id: new Expression('"body_revise-" ~ args["body"].id'),
        tokenKey: '_csrf_token',
    )]
    public function revise(
        Body $body,
        #[CurrentUser]
        User $user,
    ): Response {
        $page = $this->pageToEdit(
            $body,
            $user,
        );
        $current = $page->getCurrentRevision();

        if (null === $current) {
            return $this->redirectToRoute(
                'admin/bodies/edit',
                ['body' => $body->id],
            );
        }

        $refusal = $current->getStatus()->reviseRefusal();

        // The edit page opens the existing draft, which is what the body wants to work on, so no warning is needed.
        if (ReviseRefusal::AlreadyADraft === $refusal) {
            return $this->redirectToRoute(
                'admin/bodies/edit',
                ['body' => $body->id],
            );
        }

        if (ReviseRefusal::UnderReview === $refusal) {
            $this->addFlash(
                AlertTypes::Warning->value,
                $this->translator->trans(
                    'This page is under review by the board. Wait for their decision before revising it again.',
                ),
            );

            return $this->redirectToRoute(
                'admin/bodies/view',
                ['body' => $body->id],
            );
        }

        if (ReviseRefusal::Closed === $refusal) {
            $this->addFlash(
                AlertTypes::Warning->value,
                $this->translator->trans('This page was closed. Get in touch with the board to reopen it.'),
            );

            return $this->redirectToRoute(
                'admin/bodies/view',
                ['body' => $body->id],
            );
        }

        $this->revisionReviewService->startDraft(
            $current,
            $user,
        );

        return $this->redirectToRoute(
            'admin/bodies/edit',
            ['body' => $body->id],
        );
    }

    /**
     * The page to edit, starting one when this body has never had one. Creating it is the same right as editing it: an
     * installed member or the board.
     */
    private function pageToEdit(
        Body $body,
        User $user,
    ): BodyInformation {
        $page = $body->bodyInformation;

        if (null !== $page) {
            $this->denyAccessUnlessGranted(
                RevisionVoter::SUBMIT,
                $page,
            );

            if (null === $page->getCurrentRevision()) {
                $this->bodyPageService->startFirstDraft(
                    $page,
                    $user,
                );
            }

            return $page;
        }

        if (!$this->mayStartAPage($body)) {
            throw $this->createAccessDeniedException('You are not allowed to write this body\'s page.');
        }

        return $this->bodyPageService->createPage(
            $body,
            $user,
        );
    }

    /**
     * Whether this member may write a page for a body that has none yet. The voter needs a page to read the body from,
     * so before there is one the same check is applied here: the board, or a member installed in the body.
     */
    private function mayStartAPage(Body $body): bool
    {
        if ($this->isGranted(UserRoles::Board->value)) {
            return true;
        }

        $user = $this->getUser();
        if (!$user instanceof User) {
            return false;
        }

        foreach ($user->member->getCurrentBodyInstallations() as $installation) {
            if ($installation->body->id === $body->id) {
                return true;
            }
        }

        return false;
    }
}
