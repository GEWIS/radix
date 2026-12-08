<?php

declare(strict_types=1);

namespace App\Controller\Career;

use App\Controller\Application\AbstractRevisionReviewController;
use App\Controller\Application\HandlesFormFlowTrait;
use App\Controller\Application\HoldsEditLockTrait;
use App\Entity\Application\Enums\AlertTypes;
use App\Entity\Application\Enums\ReviseRefusal;
use App\Entity\Application\RevisionInterface;
use App\Entity\Career\Company;
use App\Entity\Career\CompanyRevision;
use App\Entity\User\CompanyUser;
use App\Entity\User\Enums\UserRoles;
use App\Form\Career\CompanyProfile\CompanyProfileData;
use App\Form\Career\CompanyProfile\CompanyProfileFlowType;
use App\Repository\Career\CompanyAuditLogRepository;
use App\Repository\Career\CompanyRevisionCommentRepository;
use App\Security\Application\RevisionVoter;
use App\Service\Application\ContentImageUploadService;
use App\Service\Career\CompanyContentImageStore;
use App\Service\Career\CompanyDraftService;
use App\ViewModel\Application\Review\RevisionAudience;
use App\ViewModel\Application\RevisionActions;
use Override;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;
use Symfony\Component\Security\Http\Attribute\IsGranted;

use function assert;

/**
 * A company's own profile: what is live, what it is working on, and the status of a proposal with the committee.
 *
 * A company never edits what is public. It works on a draft, submits it, and the committee decides; until then the
 * approved version is what visitors see. Every action here resolves the company from the signed-in representative
 * rather than from the URL, so there is no parameter that can point at another company's profile.
 */
#[IsGranted(
    attribute: UserRoles::Company->value,
    message: 'You are not allowed to view companies.',
)]
#[Route(
    path: '/company/profile',
    name: 'company/',
)]
class CompanyProfileController extends AbstractRevisionReviewController
{
    use HandlesFormFlowTrait;
    use HoldsEditLockTrait;

    public function __construct(
        private readonly CompanyRevisionCommentRepository $commentRepository,
        private readonly CompanyAuditLogRepository $auditLogRepository,
        private readonly CompanyDraftService $companyDraftService,
        private readonly CompanyContentImageStore $contentImageStore,
        private readonly ContentImageUploadService $contentImageUpload,
    ) {
    }

    #[Route(
        path: '',
        name: 'profile',
        methods: ['GET'],
    )]
    public function view(
        #[CurrentUser]
        CompanyUser $companyUser,
    ): Response {
        $company = $companyUser->company;

        return $this->render(
            'career/company/profile.html.twig',
            [
                'company' => $company,
                'timeline' => $this->auditLogRepository->findRecentForCompany($company),
            ],
        );
    }

    #[Route(
        path: '/content-images/upload',
        name: 'profile/content_images/upload',
        methods: [
            'POST',
        ],
    )]
    #[IsCsrfTokenValid(
        id: 'company_content_image_upload',
        tokenKey: '_csrf_token',
    )]
    public function uploadContentImage(
        Request $request,
        #[CurrentUser]
        CompanyUser $companyUser,
    ): JsonResponse {
        // The company is the signed-in representative's own, so no parameter can point at another company's images.
        $scope = $this->contentImageStore->scope(
            $companyUser->company->id,
            null,
        );

        return $this->contentImageUpload->upload(
            $this->contentImageStore,
            $request->files->get('image'),
            $scope,
            $this->translator->trans('It is not clear which company this image belongs to.'),
            $this->translator->trans('That file cannot be used as an image in a description.'),
        );
    }

    #[Route(
        path: '/edit',
        name: 'profile/edit',
        methods: [
            'GET',
            'POST',
        ],
    )]
    public function edit(
        Request $request,
        #[CurrentUser]
        CompanyUser $companyUser,
    ): Response {
        $company = $companyUser->company;
        $this->denyAccessUnlessGranted(
            RevisionVoter::SUBMIT,
            $company,
        );

        $current = $company->getCurrentRevision();
        if (null === $current) {
            throw $this->createNotFoundException();
        }

        if (!$current->getStatus()->isEditableByAuthor()) {
            $this->addFlash(
                AlertTypes::Warning->value,
                $this->translator->trans('Your profile is not a draft right now. Revise it to start a new one.'),
            );

            return $this->redirectToRoute('company/profile');
        }

        if (
            null === $this->editLockService->acquire(
                $company,
                $companyUser,
            )
        ) {
            return $this->render(
                'career/company/edit-locked.html.twig',
                [
                    'lock' => $this->editLockService->blockingLock(
                        $company,
                        $companyUser,
                    ),
                    'backRoute' => 'company/profile',
                    'subject' => $this->translator->trans('your profile'),
                ],
            );
        }

        $run = $this->flowRun($request);

        if ($run instanceof RedirectResponse) {
            return $run;
        }

        $flow = $this->createFlow(
            CompanyProfileFlowType::class,
            CompanyProfileData::fromCompany(
                $company,
                $current,
            ),
            [
                'flow_key' => $run,
                'finish_label' => $this->translator->trans('Save draft'),
                'has_square_logo' => null !== $current->squareLogo,
                'has_banner_logo' => null !== $current->bannerLogo,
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
                    'company/profile/edit',
                    [self::FLOW_RUN => $run],
                );
            }

            $this->flashRejectedStep(
                $flow,
                $this->translator,
            );

            return $this->render(
                'career/company/profile-edit.html.twig',
                [
                    'form' => $form,
                    'company' => $company,
                    'comments' => $this->commentRepository->findThreadForCompany($company),
                    'contentImageTopic' => $this->contentImageStore->topicFor(
                        $company->id,
                        null,
                    ),
                ],
            );
        }

        $data = $flow->getData();
        assert($data instanceof CompanyProfileData);
        $data->applyTo(
            $company,
            $current,
            false,
        );

        $logoForm = $flow->get(CompanyProfileData::STEP_LOGO);
        $square = $logoForm->get('squareLogoFile')->getData();
        $banner = $logoForm->get('bannerLogoFile')->getData();

        $stored = $this->companyDraftService->saveDraft(
            $company,
            $current,
            $companyUser,
            $square instanceof UploadedFile ? $square : null,
            $banner instanceof UploadedFile ? $banner : null,
        );
        $flow->reset();

        if (!$stored) {
            $this->addFlash(
                AlertTypes::Warning->value,
                $this->translator->trans('The logo could not be stored, so the previous one is still in use.'),
            );
        }

        $this->addFlash(
            AlertTypes::Success->value,
            $this->translator->trans('Your changes are saved. Submit them for review when you are ready.'),
        );

        return $this->redirectToRoute('company/profile/status');
    }

    #[Route(
        path: '/edit/ping',
        name: 'profile/edit_ping',
        methods: ['POST'],
    )]
    #[IsCsrfTokenValid(
        id: 'company_profile_edit_lock',
        tokenKey: '_csrf_token',
    )]
    public function editPing(
        #[CurrentUser]
        CompanyUser $companyUser,
    ): JsonResponse {
        return $this->pingLock(
            $companyUser->company,
            $companyUser,
        );
    }

    #[Route(
        path: '/edit/release',
        name: 'profile/edit_release',
        methods: ['POST'],
    )]
    #[IsCsrfTokenValid(
        id: 'company_profile_edit_lock',
        tokenKey: '_csrf_token',
    )]
    public function editRelease(
        #[CurrentUser]
        CompanyUser $companyUser,
    ): JsonResponse {
        return $this->releaseLock(
            $companyUser->company,
            $companyUser,
        );
    }

    #[Route(
        path: '/revise',
        name: 'profile/revise',
        methods: ['POST'],
    )]
    #[IsCsrfTokenValid(
        id: 'company_profile_revise',
        tokenKey: '_csrf_token',
    )]
    public function revise(
        #[CurrentUser]
        CompanyUser $companyUser,
    ): Response {
        $company = $companyUser->company;
        $this->denyAccessUnlessGranted(
            RevisionVoter::SUBMIT,
            $company,
        );

        $current = $company->getCurrentRevision();
        if (null === $current) {
            throw $this->createNotFoundException();
        }

        $refusal = $current->getStatus()->reviseRefusal();

        // A draft that is already there is what the representative wants to work on, which is not worth a warning.
        if (ReviseRefusal::AlreadyADraft === $refusal) {
            return $this->redirectToRoute('company/profile/edit');
        }

        if (ReviseRefusal::UnderReview === $refusal) {
            $this->addFlash(
                AlertTypes::Warning->value,
                $this->translator->trans(
                    'Your profile is with the committee. Wait for their decision before revising it again.',
                ),
            );

            return $this->redirectToRoute('company/profile/status');
        }

        if (ReviseRefusal::Closed === $refusal) {
            $this->addFlash(
                AlertTypes::Warning->value,
                $this->translator->trans('Your profile was closed. Get in touch with the committee to reopen it.'),
            );

            return $this->redirectToRoute('company/profile');
        }

        $this->revisionReviewService->startDraft(
            $current,
            $companyUser,
        );

        return $this->redirectToRoute('company/profile/edit');
    }

    /**
     * The state of the working version: what it says, what the committee replied, and what the company can do about it
     * right now.
     */
    #[Route(
        path: '/status',
        name: 'profile/status',
        methods: ['GET'],
    )]
    public function status(
        #[CurrentUser]
        CompanyUser $companyUser,
    ): Response {
        $company = $companyUser->company;

        return $this->renderStatus(
            $company,
            $this->createDecisionForm($this->revisionActions($this->requireCurrentRevision($company))),
        );
    }

    #[Route(
        path: '/decide',
        name: 'profile/decide',
        methods: ['POST'],
    )]
    public function decide(
        Request $request,
        #[CurrentUser]
        CompanyUser $companyUser,
    ): Response {
        return $this->handleDecision(
            $request,
            $this->requireCurrentRevision($companyUser->company),
            $companyUser,
        );
    }

    /**
     * Throw away a draft and go back to what is live, for when a change turns out not to be worth making. Without it
     * the only way out of a draft the company does not want is to submit it anyway.
     */
    #[Route(
        path: '/discard',
        name: 'profile/discard',
        methods: ['POST'],
    )]
    #[IsCsrfTokenValid(
        id: 'company_profile_discard',
        tokenKey: '_csrf_token',
    )]
    public function discard(
        #[CurrentUser]
        CompanyUser $companyUser,
    ): Response {
        $company = $companyUser->company;
        $current = $this->requireCurrentRevision($company);

        $this->denyAccessUnlessGranted(
            RevisionVoter::EDIT,
            $current,
        );

        if (!$this->revisionActions($current)->isDiscardable) {
            $this->addFlash(
                AlertTypes::Warning->value,
                $this->translator->trans('This draft cannot be discarded.'),
            );

            return $this->redirectToRoute('company/profile/status');
        }

        $this->revisionReviewService->discard($current);

        $this->addFlash(
            AlertTypes::Success->value,
            $this->translator->trans('The draft was discarded and your live profile restored.'),
        );

        return $this->redirectToRoute('company/profile');
    }

    #[Route(
        path: '/comment',
        name: 'profile/comment',
        methods: ['POST'],
    )]
    #[IsCsrfTokenValid(
        id: 'company_profile_comment',
        tokenKey: '_csrf_token',
    )]
    public function comment(
        Request $request,
        #[CurrentUser]
        CompanyUser $companyUser,
    ): Response {
        $company = $companyUser->company;
        $current = $this->requireCurrentRevision($company);

        $this->handleCommentPost(
            $request,
            $current,
            $companyUser,
        );

        return $this->reviewResponse($current);
    }

    /**
     * @param FormInterface<array<string, mixed>|null> $form
     */
    private function renderStatus(
        Company $company,
        ?FormInterface $form = null,
    ): Response {
        return $this->renderReview(
            $this->requireCurrentRevision($company),
            $form,
        );
    }

    #[Override]
    protected function reviewTemplate(): string
    {
        return 'career/company/profile-status.html.twig';
    }

    /**
     * Submitting is the only decision a company gets, so the other wording is only ever reached if the workflow is
     * given one that is theirs to make.
     */
    #[Override]
    protected function decisionFlash(string $transition): string
    {
        return 'submit' === $transition
            ? $this->translator->trans('Your profile was submitted for review.')
            : $this->translator->trans('Your profile was updated.');
    }

    #[Override]
    protected function reviewAudience(): RevisionAudience
    {
        return RevisionAudience::Everyone;
    }

    /**
     * @return array<string, mixed>
     */
    #[Override]
    protected function reviewContext(
        RevisionInterface $revision,
        RevisionActions $actions,
    ): array {
        assert($revision instanceof CompanyRevision);
        $company = $revision->company;

        return [
            'company' => $company,
            'comments' => $this->commentRepository->findThreadForCompany($company),
        ];
    }

    #[Override]
    protected function reviewResponse(RevisionInterface $revision): Response
    {
        return $this->redirectToRoute('company/profile/status');
    }

    private function requireCurrentRevision(Company $company): CompanyRevision
    {
        $current = $company->getCurrentRevision();
        if (null === $current) {
            throw $this->createNotFoundException();
        }

        return $current;
    }
}
