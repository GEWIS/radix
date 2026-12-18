<?php

declare(strict_types=1);

namespace App\Controller\User;

use App\Attribute\User\Replayable;
use App\Controller\Application\HandlesFormFlowTrait;
use App\Entity\Application\Enums\AlertTypes;
use App\Entity\User\Enums\UserRoles;
use App\Entity\User\ExternalApp;
use App\Form\User\ExternalApp\ExternalAppData;
use App\Form\User\ExternalApp\ExternalAppFlowType;
use App\Repository\User\ExternalAppRepository;
use App\Service\User\ExternalAppService;
use App\Util\Pagination;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

use function assert;

/**
 * Manage the external applications that may authenticate members. An application is retired by disabling it or setting
 * an expiry rather than deleting it, so the authentication history it is tied to is kept.
 */
#[IsGranted(
    attribute: UserRoles::Admin->value,
    message: 'You are not allowed to administer external applications.',
)]
#[Route(
    path: '/admin/users/apps',
    name: 'admin/users/apps/',
)]
class AdminExternalAppController extends AbstractController
{
    use HandlesFormFlowTrait;

    public function __construct(
        private readonly ExternalAppService $externalAppService,
        private readonly TranslatorInterface $translator,
        private readonly ExternalAppRepository $externalAppRepository,
    ) {
    }

    #[Route(
        path: '',
        name: 'index',
    )]
    public function index(
        #[MapQueryParameter]
        string $search = '',
        #[MapQueryParameter]
        int $page = 1,
        #[MapQueryParameter]
        int $pageSize = Pagination::DEFAULT_PAGE_SIZE,
    ): Response {
        $pageSize = Pagination::pageSize($pageSize);
        $result = $this->externalAppRepository->findPage(
            $search,
            $page,
            $pageSize,
        );

        return $this->render(
            'user/admin/external-app/index.html.twig',
            [
                'apps' => $result['items'],
                'search' => $search,
                'currentPage' => $result['page'],
                'totalPages' => $result['totalPages'],
                'totalCount' => $result['total'],
                'pageSize' => $pageSize,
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
    public function create(Request $request): Response
    {
        $run = $this->flowRun($request);

        if ($run instanceof RedirectResponse) {
            return $run;
        }

        $flow = $this->createFlow(
            ExternalAppFlowType::class,
            new ExternalAppData(),
            ['flow_key' => $run],
        );
        $flow->handleRequest($request);

        if ($flow->isFinished()) {
            $data = $flow->getData();
            assert($data instanceof ExternalAppData);

            $externalApp = new ExternalApp();
            $data->applyTo($externalApp);
            $this->externalAppService->save($externalApp);
            $flow->reset();

            $this->addFlash(
                AlertTypes::Success->value,
                $this->translator->trans('The external application has been created.'),
            );

            return $this->redirectToRoute('admin/users/apps/index');
        }

        // Reading the step form is what acts on the clicked button and so moves the flow on, which has to happen
        // before it is asked whether the step was handed in. Not on the finished path: the handler of the finish
        // button clears the flow, and what was entered is still read there.
        $form = $flow->getStepForm();

        if ($this->stepWasHandedIn($flow)) {
            return $this->redirectToRoute(
                'admin/users/apps/create',
                [self::FLOW_RUN => $run],
            );
        }

        $this->flashRejectedStep(
            $flow,
            $this->translator,
        );

        return $this->render(
            'user/admin/external-app/form.html.twig',
            [
                'form' => $form,
                'externalApp' => null,
            ],
        );
    }

    #[Replayable]
    #[Route(
        path: '/{externalApp}/edit',
        name: 'edit',
        requirements: ['externalApp' => '\d+'],
        methods: [
            'GET',
            'POST',
        ],
    )]
    public function edit(
        Request $request,
        ExternalApp $externalApp,
    ): Response {
        $run = $this->flowRun($request);

        if ($run instanceof RedirectResponse) {
            return $run;
        }

        $flow = $this->createFlow(
            ExternalAppFlowType::class,
            ExternalAppData::fromEntity($externalApp),
            ['flow_key' => $run],
        );
        $flow->handleRequest($request);

        if ($flow->isFinished()) {
            $data = $flow->getData();
            assert($data instanceof ExternalAppData);

            $data->applyTo($externalApp);
            $this->externalAppService->save($externalApp);
            $flow->reset();

            $this->addFlash(
                AlertTypes::Success->value,
                $this->translator->trans('The external application has been updated.'),
            );

            return $this->redirectToRoute('admin/users/apps/index');
        }

        // Reading the step form is what acts on the clicked button and so moves the flow on, which has to happen
        // before it is asked whether the step was handed in. Not on the finished path: the handler of the finish
        // button clears the flow, and what was entered is still read there.
        $form = $flow->getStepForm();

        if ($this->stepWasHandedIn($flow)) {
            return $this->redirectToRoute(
                'admin/users/apps/edit',
                [
                    'externalApp' => $externalApp->id,
                    self::FLOW_RUN => $run,
                ],
            );
        }

        $this->flashRejectedStep(
            $flow,
            $this->translator,
        );

        return $this->render(
            'user/admin/external-app/form.html.twig',
            [
                'form' => $form,
                'externalApp' => $externalApp,
            ],
        );
    }
}
