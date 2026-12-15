<?php

declare(strict_types=1);

namespace App\Controller\Career;

use App\Attribute\User\Replayable;
use App\Controller\Application\HandlesFormFlowTrait;
use App\Controller\Application\HoldsEditLockTrait;
use App\Entity\Application\Enums\AlertTypes;
use App\Entity\Application\Enums\ReviseRefusal;
use App\Entity\Career\Vacancy;
use App\Entity\Career\VacancyRevision;
use App\Entity\User\Enums\UserRoles;
use App\Entity\User\User;
use App\Form\Career\VacancyProfile\VacancyData;
use App\Form\Career\VacancyProfile\VacancyFlowType;
use App\Repository\Career\VacancyRevisionCommentRepository;
use App\Repository\Career\VacancyRevisionRepository;
use App\Security\Application\RevisionVoter;
use App\Service\Application\RevisionReviewService;
use App\Service\Career\CareerOverviewCountsProvider;
use App\Service\Career\CompanyContentImageStore;
use App\Service\Career\VacancyDraftService;
use App\Service\Career\VacancyFormMapper;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

use function assert;

/**
 * Vacancies across every company, from the board's side. Like a company profile, a vacancy is revised rather than
 * edited once it has been approved, so what is public only changes when a reviewer approves it.
 */
#[IsGranted(
    attribute: UserRoles::CompanyAdmin->value,
    message: 'You are not allowed to administer companies.',
)]
#[Route(
    path: '/admin/career/vacancies',
    name: 'admin/career/vacancies/',
)]
class AdminVacancyController extends AbstractController
{
    use HandlesFormFlowTrait;
    use HoldsEditLockTrait;

    public function __construct(
        private readonly CareerOverviewCountsProvider $overviewCounts,
        private readonly VacancyRevisionRepository $revisionRepository,
        private readonly VacancyRevisionCommentRepository $commentRepository,
        private readonly RevisionReviewService $revisionReviewService,
        private readonly TranslatorInterface $translator,
        private readonly VacancyFormMapper $vacancyFormMapper,
        private readonly VacancyDraftService $vacancyDraftService,
        private readonly CompanyContentImageStore $contentImageStore,
    ) {
    }

    #[Route(
        path: '',
        name: 'index',
    )]
    public function index(): Response
    {
        return $this->render(
            'career/admin/vacancies/index.html.twig',
            [
                'counts' => $this->overviewCounts->counts(),
                'awaitingReview' => $this->revisionRepository->countForReview(),
            ],
        );
    }

    #[Replayable]
    #[Route(
        path: '/create',
        name: 'create',
        methods: [
            'GET',
            'POST',
        ],
    )]
    public function create(
        Request $request,
        #[CurrentUser]
        User $user,
    ): Response {
        $vacancy = new Vacancy();
        $vacancy->published = true;

        $revision = new VacancyRevision();
        $revision->setAuthor($user->member);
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
                'admin' => true,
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
                    'admin/career/vacancies/create',
                    [self::FLOW_RUN => $run],
                );
            }

            $this->flashRejectedStep(
                $flow,
                $this->translator,
            );

            return $this->render(
                'career/admin/vacancies/create.html.twig',
                [
                    'form' => $form,
                    'contentImageTopic' => $this->contentImageStore->topicFor(
                        null,
                        $run,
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
            true,
        );

        $this->vacancyDraftService->createDraft(
            $vacancy,
            $revision,
            $run,
        );
        $flow->reset();

        $this->addFlash(
            AlertTypes::Success->value,
            $this->translator->trans('The vacancy was saved as a draft. Submit it for review when you are ready.'),
        );

        return $this->redirectToRoute('admin/career/vacancies/index');
    }

    #[Route(
        path: '/{vacancy}/edit/ping',
        name: 'edit_ping',
        requirements: ['vacancy' => '\\d+'],
        methods: ['POST'],
    )]
    #[IsCsrfTokenValid(
        id: new Expression('"career_vacancy_edit_lock-" ~ args["vacancy"].id'),
        tokenKey: '_csrf_token',
    )]
    public function editPing(
        #[CurrentUser]
        User $user,
        Vacancy $vacancy,
    ): JsonResponse {
        return $this->pingLock(
            $vacancy,
            $user,
        );
    }

    #[Route(
        path: '/{vacancy}/edit/release',
        name: 'edit_release',
        requirements: ['vacancy' => '\\d+'],
        methods: ['POST'],
    )]
    #[IsCsrfTokenValid(
        id: new Expression('"career_vacancy_edit_lock-" ~ args["vacancy"].id'),
        tokenKey: '_csrf_token',
    )]
    public function editRelease(
        #[CurrentUser]
        User $user,
        Vacancy $vacancy,
    ): JsonResponse {
        return $this->releaseLock(
            $vacancy,
            $user,
        );
    }

    #[Replayable]
    #[Route(
        path: '/{vacancy}/edit',
        name: 'edit',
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
        User $user,
    ): Response {
        $this->denyAccessUnlessGranted(
            RevisionVoter::SUBMIT,
            $vacancy,
        );

        $current = $vacancy->getCurrentRevision();
        if (null === $current) {
            throw $this->createNotFoundException();
        }

        if (!$current->getStatus()->isEditableByAuthor()) {
            $this->addFlash(
                AlertTypes::Warning->value,
                $this->translator->trans('This vacancy is not a draft. Revise it to start a new one.'),
            );

            return $this->redirectToRoute('admin/career/vacancies/index');
        }

        $lock = $this->editLockService->acquire(
            $vacancy,
            $user,
            $request->query->getBoolean('take') && $this->isGranted(UserRoles::Board->value),
        );
        if (null === $lock) {
            return $this->render(
                'career/admin/vacancies/edit-locked.html.twig',
                [
                    'vacancy' => $vacancy,
                    'lock' => $this->editLockService->blockingLock(
                        $vacancy,
                        $user,
                    ),
                ],
            );
        }

        // A vacancy belongs to whichever company sold the package it is attached to, so leaving the choice open would
        // let an edit move the posting to another company. Creating one is where that choice is actually made.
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
                'admin' => true,
                'company' => $vacancy->getCompany(),
                'current_package_id' => $vacancy->package->id,
                'flow_key' => $run,
                'finish_label' => $this->translator->trans('Save changes'),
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
                    'admin/career/vacancies/edit',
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
                'career/admin/vacancies/edit.html.twig',
                [
                    'form' => $form,
                    'vacancy' => $vacancy,
                    'comments' => $this->commentRepository->findThreadForVacancy($vacancy),
                    'contentImageTopic' => $this->contentImageStore->topicFor(
                        $vacancy->getCompany()->id,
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
            true,
            true,
        );

        $this->vacancyDraftService->saveDraft(
            $vacancy,
            $current,
            $user,
        );
        $flow->reset();
        $this->editLockService->release(
            $vacancy,
            $user,
        );

        $this->addFlash(
            AlertTypes::Success->value,
            $this->translator->trans('Changes saved. Submit the revision for review when you are ready.'),
        );

        return $this->redirectToRoute(
            'admin/career/companies/vacancies',
            ['company' => $vacancy->getCompany()->id],
        );
    }

    #[Route(
        path: '/{vacancy}/revise',
        name: 'revise',
        requirements: ['vacancy' => '\d+'],
        methods: ['POST'],
    )]
    #[IsCsrfTokenValid(
        id: new Expression('"vacancy_revise-" ~ args["vacancy"].id'),
        tokenKey: '_csrf_token',
    )]
    public function revise(
        Vacancy $vacancy,
        #[CurrentUser]
        User $user,
    ): Response {
        $this->denyAccessUnlessGranted(
            RevisionVoter::SUBMIT,
            $vacancy,
        );

        $current = $vacancy->getCurrentRevision();
        if (null === $current) {
            throw $this->createNotFoundException();
        }

        $refusal = $current->getStatus()->reviseRefusal();
        if (null !== $refusal) {
            // trans() is called per arm (not around the match) so each literal stays statically extractable.
            $this->addFlash(
                AlertTypes::Warning->value,
                match ($refusal) {
                    ReviseRefusal::AlreadyADraft => $this->translator->trans('There is already a draft to work on.'),
                    ReviseRefusal::UnderReview => $this->translator->trans(
                        'This vacancy is under review by the committee and cannot be revised until they have decided.',
                    ),
                    ReviseRefusal::Closed => $this->translator->trans(
                        'This vacancy was closed by the board and can no longer be revised.',
                    ),
                },
            );

            // The edit page opens the existing draft; anything else has nothing to edit yet.
            return ReviseRefusal::AlreadyADraft === $refusal
                ? $this->backToEdit($vacancy)
                : $this->redirectToRoute('admin/career/vacancies/index');
        }

        $this->revisionReviewService->startDraft(
            $current,
            $user,
        );

        $this->addFlash(
            AlertTypes::Success->value,
            $this->translator->trans('A new draft was created. Edit it and submit it for review.'),
        );

        return $this->backToEdit($vacancy);
    }

    private function backToEdit(Vacancy $vacancy): Response
    {
        return $this->redirectToRoute(
            'admin/career/vacancies/edit',
            ['vacancy' => $vacancy->id],
        );
    }
}
