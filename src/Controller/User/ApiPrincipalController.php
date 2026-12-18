<?php

declare(strict_types=1);

namespace App\Controller\User;

use App\Entity\User\ApiPrincipal;
use App\Entity\User\Enums\UserRoles;
use App\Form\User\ApiPrincipalType;
use App\Service\User\ApiPrincipalService;
use App\Util\Pagination;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;
use Symfony\Component\Security\Http\Attribute\IsGranted;

use function Symfony\Component\Translation\t;

/**
 * Bearer tokens are credentials rather than a page about them, so reading the list requires an administrator as much
 * as changing it does; the association's administrator is named next to the register's because a token is not the
 * register. The guard is on the controller rather than in the firewall, so it applies wherever the page is mounted.
 */
#[IsGranted(
    new Expression(
        'is_granted("' . UserRoles::Admin->value . '") or is_granted("' . UserRoles::RegisterAdmin->value . '")',
    ),
)]
#[Route(path: '/users/api-principals')]
final class ApiPrincipalController extends AbstractController
{
    public function __construct(private readonly ApiPrincipalService $apiPrincipalService)
    {
    }

    #[Route(
        path: '',
        name: 'user_api_principal_index',
        methods: ['GET'],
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
        $result = $this->apiPrincipalService->paginate(
            $page,
            $pageSize,
            $search,
        );

        return $this->render(
            'user/admin/api-principal/index.html.twig',
            [
                'principals' => $result['items'],
                'search' => $search,
                'currentPage' => $result['page'],
                'totalPages' => $result['totalPages'],
                'totalCount' => $result['total'],
                'pageSize' => $pageSize,
            ],
        );
    }

    #[Route(
        path: '/create',
        name: 'user_api_principal_create',
        methods: [
            'GET',
            'POST',
        ],
    )]
    public function create(Request $request): Response
    {
        $principal = new ApiPrincipal();
        $form = $this->createForm(
            ApiPrincipalType::class,
            $principal,
        );
        $form->handleRequest($request);

        if (
            $form->isSubmitted()
            && $form->isValid()
        ) {
            $token = $this->apiPrincipalService->create($principal);

            $this->addFlash(
                'success',
                t(
                    'Succesfully created %entity%!',
                    ['%entity%' => t('API principal')],
                ),
            );
            $this->addFlash(
                'info',
                t(
                    'Your API token is "%token%". This value will NOT be shown again!',
                    ['%token%' => $token],
                ),
            );

            return $this->redirectToRoute('user_api_principal_index');
        }

        return $this->render(
            'user/admin/api-principal/create.html.twig',
            ['form' => $form],
        );
    }

    #[Route(
        path: '/{id}',
        name: 'user_api_principal_edit',
        requirements: ['id' => '\d+'],
        methods: [
            'GET',
            'POST',
        ],
    )]
    public function edit(
        Request $request,
        int $id,
    ): Response {
        $principal = $this->apiPrincipalService->find($id);

        if (null === $principal) {
            return $this->redirectToIndexAsUnknown();
        }

        $form = $this->createForm(
            ApiPrincipalType::class,
            $principal,
        );
        $form->handleRequest($request);

        if (
            $form->isSubmitted()
            && $form->isValid()
        ) {
            $this->apiPrincipalService->save($principal);

            $this->addFlash(
                'success',
                t(
                    'Change(s) of %entity% have been saved!',
                    ['%entity%' => t('API principal')],
                ),
            );

            return $this->redirectToRoute('user_api_principal_index');
        }

        return $this->render(
            'user/admin/api-principal/edit.html.twig',
            ['form' => $form],
        );
    }

    #[Route(
        path: '/revoke/{id}',
        name: 'user_api_principal_revoke',
        requirements: ['id' => '\d+'],
        methods: ['POST'],
    )]
    #[IsCsrfTokenValid(
        new Expression("'api_principal_revoke-' ~ args['id']"),
        tokenKey: '_csrf_token',
    )]
    public function revoke(int $id): Response
    {
        $principal = $this->apiPrincipalService->find($id);

        if (null === $principal) {
            return $this->redirectToIndexAsUnknown();
        }

        $this->apiPrincipalService->revoke($principal);

        $this->addFlash(
            'success',
            t(
                'Succesfully revoked %entity%!',
                ['%entity%' => t('API principal')],
            ),
        );

        return $this->redirectToRoute('user_api_principal_index');
    }

    /**
     * A principal that is gone is not worth a 404 page: the overview shows a warning and stays reachable.
     */
    private function redirectToIndexAsUnknown(): RedirectResponse
    {
        $this->addFlash(
            'warning',
            t(
                'Could not find %entity%!',
                ['%entity%' => t('API principal')],
            ),
        );

        return $this->redirectToRoute('user_api_principal_index');
    }
}
