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
use App\Entity\Career\Vacancy;
use App\Entity\Career\VacancyRevision;
use App\Entity\User\CompanyUser;
use App\Entity\User\Enums\UserRoles;
use App\Form\Career\VacancyProfile\VacancyData;
use App\Form\Career\VacancyProfile\VacancyFlowType;
use App\Repository\Career\VacancyRepository;
use App\Repository\Career\VacancyRevisionCommentRepository;
use App\Security\Application\RevisionVoter;
use App\Service\Career\CompanyContentImageStore;
use App\Service\Career\VacancyDraftService;
use App\Service\Career\VacancyFormMapper;
use App\ViewModel\Application\Review\RevisionAudience;
use App\ViewModel\Application\RevisionActions;
use App\ViewModel\Career\Portal\CompanyVacancyOverview;
use Override;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;
use Symfony\Component\Security\Http\Attribute\IsGranted;

use function assert;

/**
 * A company's own vacancies: what it has posted, what it is working on, and where each proposal stands.
 *
 * Everything is scoped to the signed-in representative's company. A vacancy reached by id is checked against it, so a
 * crafted URL lands on a 404 rather than on another company's posting.
 */
#[IsGranted(
    attribute: UserRoles::Company->value,
    message: 'You are not allowed to view companies.',
)]
#[Route(
    path: '/company/vacancies',
    name: 'company/',
)]
class CompanyVacancyController extends AbstractRevisionReviewController
{
    use HandlesFormFlowTrait;
    use HoldsEditLockTrait;

    public function __construct(
        private readonly VacancyRepository $vacancyRepository,
        private readonly VacancyRevisionCommentRepository $commentRepository,
        private readonly VacancyDraftService $vacancyDraftService,
        private readonly VacancyFormMapper $vacancyFormMapper,
        private readonly CompanyContentImageStore $contentImageStore,
    ) {
    }

    #[Route(
        path: '',
        name: 'vacancies',
        methods: ['GET'],
    )]
    public function index(
        Request $request,
        #[CurrentUser]
        CompanyUser $companyUser,
    ): Response {
        $company = $companyUser->company;

        return $this->render(
            'career/company/vacancies.html.twig',
            [
                'company' => $company,
                'overview' => CompanyVacancyOverview::build(
                    $this->vacancyRepository->findAllForCompany($company),
                    $request->query->getString('filter'),
                ),
            ],
        );
    }

    #[Route(
        path: '/create',
        name: 'vacancies/create',
        methods: [
            'GET',
            'POST',
        ],
    )]
    public function create(
        Request $request,
        #[CurrentUser]
        CompanyUser $companyUser,
    ): Response {
        $company = $companyUser->company;

        $vacancy = new Vacancy();
        $vacancy->published = true;

        $revision = new VacancyRevision();
        $revision->setAuthorCompanyUser($companyUser);
        $vacancy->addRevision($revision);
        $vacancy->setCurrentRevision($revision);

        $run = $this->flowRun($request);

        if ($run instanceof RedirectResponse) {
            return $run;
        }

        $flow = $this->createFlow(
            VacancyFlowType::class,
            new VacancyData(),
            [
                'company' => $company,
                'flow_key' => $run,
                'finish_label' => $this->translator->trans('Save draft'),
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
                    'company/vacancies/create',
                    [self::FLOW_RUN => $run],
                );
            }

            $this->flashRejectedStep(
                $flow,
                $this->translator,
            );

            return $this->render(
                'career/company/vacancy-edit.html.twig',
                [
                    'form' => $form,
                    'company' => $company,
                    'vacancy' => null,
                    'contentImageTopic' => $this->contentImageStore->topicFor(
                        $company->id,
                        null,
                    ),
                ],
            );
        }

        $data = $flow->getData();
        assert($data instanceof VacancyData);
        $this->vacancyFormMapper->apply(
            $data,
            $vacancy,
            $revision,
            true,
            false,
        );

        $this->vacancyDraftService->createDraft(
            $vacancy,
            $revision,
        );
        $flow->reset();

        $this->addFlash(
            AlertTypes::Success->value,
            $this->translator->trans('Your vacancy is saved as a draft. Submit it for review when you are ready.'),
        );

        return $this->redirectToRoute(
            'company/vacancies/status',
            ['vacancy' => $vacancy->id],
        );
    }

    #[Route(
        path: '/{vacancy}/edit',
        name: 'vacancies/edit',
        requirements: ['vacancy' => '\d+'],
        methods: [
            'GET',
            'POST',
        ],
    )]
    public function edit(
        Request $request,
        Vacancy $vacancy,
        #[CurrentUser]
        CompanyUser $companyUser,
    ): Response {
        $company = $this->requireOwn(
            $vacancy,
            $companyUser,
        );
        $this->denyAccessUnlessGranted(
            RevisionVoter::SUBMIT,
            $vacancy,
        );

        $current = $this->requireCurrentRevision($vacancy);

        if (!$current->getStatus()->isEditableByAuthor()) {
            $this->addFlash(
                AlertTypes::Warning->value,
                $this->translator->trans('This vacancy is not a draft right now. Revise it to start a new one.'),
            );

            return $this->backToStatus($vacancy);
        }

        if (
            null === $this->editLockService->acquire(
                $vacancy,
                $companyUser,
            )
        ) {
            return $this->render(
                'career/company/edit-locked.html.twig',
                [
                    'lock' => $this->editLockService->blockingLock(
                        $vacancy,
                        $companyUser,
                    ),
                    'backRoute' => 'company/vacancies',
                    'subject' => $this->translator->trans('this vacancy'),
                ],
            );
        }

        // The slug and the package take effect the moment they are saved rather than when the committee agrees, so a
        // company may only still set them while nothing of the vacancy is public yet.
        $identityEditable = null === $vacancy->getLiveRevision();

        $run = $this->flowRun($request);

        if ($run instanceof RedirectResponse) {
            return $run;
        }

        $flow = $this->createFlow(
            VacancyFlowType::class,
            VacancyData::fromVacancy(
                $vacancy,
                $current,
            ),
            [
                'company' => $company,
                'identity_editable' => $identityEditable,
                'current_package_id' => $vacancy->package->id,
                'flow_key' => $run,
                'finish_label' => $this->translator->trans('Save draft'),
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
                    'company/vacancies/edit',
                    [
                        'vacancy' => $vacancy->id,
                        self::FLOW_RUN => $run,
                    ],
                );
            }

            $this->flashRejectedStep(
                $flow,
                $this->translator,
            );

            return $this->render(
                'career/company/vacancy-edit.html.twig',
                [
                    'form' => $form,
                    'company' => $company,
                    'vacancy' => $vacancy,
                    'comments' => $this->commentRepository->findThreadForVacancy($vacancy),
                    'contentImageTopic' => $this->contentImageStore->topicFor(
                        $company->id,
                        null,
                    ),
                ],
            );
        }

        $data = $flow->getData();
        assert($data instanceof VacancyData);
        $this->vacancyFormMapper->apply(
            $data,
            $vacancy,
            $current,
            $identityEditable,
            false,
        );

        $this->vacancyDraftService->saveDraft(
            $vacancy,
            $current,
            $companyUser,
        );
        $flow->reset();

        $this->addFlash(
            AlertTypes::Success->value,
            $this->translator->trans('Your changes are saved. Submit them for review when you are ready.'),
        );

        return $this->backToStatus($vacancy);
    }

    #[Route(
        path: '/{vacancy}/edit/ping',
        name: 'vacancies/edit_ping',
        requirements: ['vacancy' => '\\d+'],
        methods: ['POST'],
    )]
    #[IsCsrfTokenValid(
        id: new Expression('"company_vacancy_edit_lock-" ~ args["vacancy"].id'),
        tokenKey: '_csrf_token',
    )]
    public function editPing(
        #[CurrentUser]
        CompanyUser $companyUser,
        Vacancy $vacancy,
    ): JsonResponse {
        $this->requireOwn(
            $vacancy,
            $companyUser,
        );

        return $this->pingLock(
            $vacancy,
            $companyUser,
        );
    }

    #[Route(
        path: '/{vacancy}/edit/release',
        name: 'vacancies/edit_release',
        requirements: ['vacancy' => '\\d+'],
        methods: ['POST'],
    )]
    #[IsCsrfTokenValid(
        id: new Expression('"company_vacancy_edit_lock-" ~ args["vacancy"].id'),
        tokenKey: '_csrf_token',
    )]
    public function editRelease(
        #[CurrentUser]
        CompanyUser $companyUser,
        Vacancy $vacancy,
    ): JsonResponse {
        $this->requireOwn(
            $vacancy,
            $companyUser,
        );

        return $this->releaseLock(
            $vacancy,
            $companyUser,
        );
    }

    #[Route(
        path: '/{vacancy}/revise',
        name: 'vacancies/revise',
        requirements: ['vacancy' => '\d+'],
        methods: ['POST'],
    )]
    #[IsCsrfTokenValid(
        id: new Expression('"company_vacancy_revise-" ~ args["vacancy"].id'),
        tokenKey: '_csrf_token',
    )]
    public function revise(
        Vacancy $vacancy,
        #[CurrentUser]
        CompanyUser $companyUser,
    ): Response {
        $this->requireOwn(
            $vacancy,
            $companyUser,
        );
        $this->denyAccessUnlessGranted(
            RevisionVoter::SUBMIT,
            $vacancy,
        );

        $current = $this->requireCurrentRevision($vacancy);

        $refusal = $current->getStatus()->reviseRefusal();

        // A draft that is already there is what the representative wants to work on, which is not worth a warning.
        if (ReviseRefusal::AlreadyADraft === $refusal) {
            return $this->redirectToRoute(
                'company/vacancies/edit',
                ['vacancy' => $vacancy->id],
            );
        }

        if (ReviseRefusal::UnderReview === $refusal) {
            $this->addFlash(
                AlertTypes::Warning->value,
                $this->translator->trans(
                    'This vacancy is with the committee. Wait for their decision before revising it again.',
                ),
            );

            return $this->backToStatus($vacancy);
        }

        if (ReviseRefusal::Closed === $refusal) {
            $this->addFlash(
                AlertTypes::Warning->value,
                $this->translator->trans('This vacancy was closed. Get in touch with the committee to reopen it.'),
            );

            return $this->backToStatus($vacancy);
        }

        $this->revisionReviewService->startDraft(
            $current,
            $companyUser,
        );

        return $this->redirectToRoute(
            'company/vacancies/edit',
            ['vacancy' => $vacancy->id],
        );
    }

    #[Route(
        path: '/{vacancy}/status',
        name: 'vacancies/status',
        requirements: ['vacancy' => '\d+'],
        methods: ['GET'],
    )]
    public function status(
        Vacancy $vacancy,
        #[CurrentUser]
        CompanyUser $companyUser,
    ): Response {
        $this->requireOwn(
            $vacancy,
            $companyUser,
        );

        return $this->renderStatus(
            $vacancy,
            $this->createDecisionForm($this->revisionActions($this->requireCurrentRevision($vacancy))),
        );
    }

    #[Route(
        path: '/{vacancy}/decide',
        name: 'vacancies/decide',
        requirements: ['vacancy' => '\d+'],
        methods: ['POST'],
    )]
    public function decide(
        Request $request,
        Vacancy $vacancy,
        #[CurrentUser]
        CompanyUser $companyUser,
    ): Response {
        $this->requireOwn(
            $vacancy,
            $companyUser,
        );

        return $this->handleDecision(
            $request,
            $this->requireCurrentRevision($vacancy),
            $companyUser,
        );
    }

    #[Route(
        path: '/{vacancy}/comment',
        name: 'vacancies/comment',
        requirements: ['vacancy' => '\d+'],
        methods: ['POST'],
    )]
    #[IsCsrfTokenValid(
        id: new Expression('"company_vacancy_comment-" ~ args["vacancy"].id'),
        tokenKey: '_csrf_token',
    )]
    public function comment(
        Request $request,
        Vacancy $vacancy,
        #[CurrentUser]
        CompanyUser $companyUser,
    ): Response {
        $this->requireOwn(
            $vacancy,
            $companyUser,
        );
        $current = $this->requireCurrentRevision($vacancy);

        $this->handleCommentPost(
            $request,
            $current,
            $companyUser,
        );

        return $this->backToStatus($vacancy);
    }

    /**
     * Throw away a draft and go back to what is live, for when a proposal turns out not to be worth submitting.
     */
    #[Route(
        path: '/{vacancy}/discard',
        name: 'vacancies/discard',
        requirements: ['vacancy' => '\d+'],
        methods: ['POST'],
    )]
    #[IsCsrfTokenValid(
        id: new Expression('"company_vacancy_discard-" ~ args["vacancy"].id'),
        tokenKey: '_csrf_token',
    )]
    public function discard(
        Vacancy $vacancy,
        #[CurrentUser]
        CompanyUser $companyUser,
    ): Response {
        $this->requireOwn(
            $vacancy,
            $companyUser,
        );
        $current = $this->requireCurrentRevision($vacancy);

        $this->denyAccessUnlessGranted(
            RevisionVoter::EDIT,
            $current,
        );

        if (!$this->revisionActions($current)->isDiscardable) {
            $this->addFlash(
                AlertTypes::Warning->value,
                $this->translator->trans('This draft cannot be discarded.'),
            );

            return $this->backToStatus($vacancy);
        }

        $this->revisionReviewService->discard($current);

        $this->addFlash(
            AlertTypes::Success->value,
            $this->translator->trans('The draft was discarded and your live vacancy restored.'),
        );

        return $this->redirectToRoute('company/vacancies');
    }

    /**
     * @param FormInterface<array<string, mixed>|null> $form
     */
    private function renderStatus(
        Vacancy $vacancy,
        ?FormInterface $form = null,
    ): Response {
        return $this->renderReview(
            $this->requireCurrentRevision($vacancy),
            $form,
        );
    }

    #[Override]
    protected function reviewTemplate(): string
    {
        return 'career/company/vacancy-status.html.twig';
    }

    /**
     * Submitting is the only decision a company gets, so the other wording is only ever reached if the workflow is
     * given one that is theirs to make.
     */
    #[Override]
    protected function decisionFlash(string $transition): string
    {
        return 'submit' === $transition
            ? $this->translator->trans('Your vacancy was submitted for review.')
            : $this->translator->trans('Your vacancy was updated.');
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
        assert($revision instanceof VacancyRevision);
        $vacancy = $revision->vacancy;

        return [
            'vacancy' => $vacancy,
            'comments' => $this->commentRepository->findThreadForVacancy($vacancy),
        ];
    }

    #[Override]
    protected function reviewResponse(RevisionInterface $revision): Response
    {
        assert($revision instanceof VacancyRevision);

        return $this->backToStatus($revision->vacancy);
    }

    /**
     * A vacancy reached by id must belong to the signed-in representative's company; anything else is a 404, not a
     * refusal, so a crafted URL says nothing about what exists.
     */
    private function requireOwn(
        Vacancy $vacancy,
        CompanyUser $companyUser,
    ): Company {
        $company = $companyUser->company;
        if ($vacancy->getCompany() !== $company) {
            throw new NotFoundHttpException();
        }

        return $company;
    }

    private function requireCurrentRevision(Vacancy $vacancy): VacancyRevision
    {
        $current = $vacancy->getCurrentRevision();
        if (null === $current) {
            throw $this->createNotFoundException();
        }

        return $current;
    }

    private function backToStatus(Vacancy $vacancy): Response
    {
        return $this->redirectToRoute(
            'company/vacancies/status',
            ['vacancy' => $vacancy->id],
        );
    }
}
