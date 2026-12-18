<?php

declare(strict_types=1);

namespace App\Controller\Association;

use App\Attribute\Application\RendersOnSuccess;
use App\Controller\Application\RendersRejectedSubmissionTrait;
use App\Entity\Register\SavedQuery;
use App\Form\Association\QueryExportType;
use App\Form\Association\QuerySaveType;
use App\Form\SubmitButtons;
use App\Service\Association\QueryService;
use App\Util\Pagination;
use Doctrine\ORM\Exception\ORMException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;

use function array_slice;
use function count;
use function min;
use function str_replace;

#[Route(path: '/query')]
final class QueryController extends AbstractController
{
    use RendersRejectedSubmissionTrait;

    private const string LAST_QUERY_SESSION_KEY = 'query.last';

    public function __construct(private readonly QueryService $queryService)
    {
    }

    #[Route(
        path: '',
        name: 'query_index',
        methods: [
            'GET',
            'POST',
        ],
    )]
    #[RendersOnSuccess]
    public function index(
        Request $request,
        #[MapQueryParameter]
        int $page = 1,
        #[MapQueryParameter]
        int $pageSize = Pagination::DEFAULT_PAGE_SIZE,
    ): Response {
        return $this->page(
            $request,
            null,
            $page,
            $pageSize,
        );
    }

    /**
     * Show a stored query, and its result.
     */
    #[Route(
        path: '/show/{query}',
        name: 'query_show',
        requirements: ['query' => '[0-9]+'],
        methods: [
            'GET',
            'POST',
        ],
    )]
    #[RendersOnSuccess]
    public function show(
        Request $request,
        int $query,
        #[MapQueryParameter]
        int $page = 1,
        #[MapQueryParameter]
        int $pageSize = Pagination::DEFAULT_PAGE_SIZE,
    ): Response {
        $savedQuery = $this->queryService->getSavedQuery($query);

        if (null === $savedQuery) {
            throw $this->createNotFoundException();
        }

        return $this->page(
            $request,
            $savedQuery,
            $page,
            $pageSize,
        );
    }

    #[Route(
        path: '/delete/{query}',
        name: 'query_delete',
        requirements: ['query' => '[0-9]+'],
        methods: ['POST'],
    )]
    #[IsCsrfTokenValid(
        new Expression("'query_delete-' ~ args['query']"),
        tokenKey: '_csrf_token',
    )]
    public function delete(int $query): Response
    {
        $savedQuery = $this->queryService->getSavedQuery($query);

        if (null === $savedQuery) {
            throw $this->createNotFoundException();
        }

        $this->queryService->delete($savedQuery);
        $this->addFlash(
            'success',
            'The stored query has been deleted.',
        );

        return $this->redirectToRoute('query_index');
    }

    /**
     * The query page, which is the same whether it was reached with a stored query or without one.
     *
     * Both the editor and the export are on this page and post back to it; they are distinguished by the form their
     * fields arrive under.
     */
    private function page(
        Request $request,
        ?SavedQuery $savedQuery,
        int $page,
        int $pageSize,
    ): Response {
        $exportForm = $this->createForm(QueryExportType::class);
        $exportForm->handleRequest($request);

        if (
            $exportForm->isSubmitted()
            && $exportForm->isValid()
        ) {
            return $this->export($exportForm->getData());
        }

        // The result belongs to the submission that produced it, and is lost on navigation to another page. The
        // last query that ran is kept in the session and runs again instead, and the editor is prefilled from it.
        $stashedQuery = null === $savedQuery
            ? $request->getSession()->get(self::LAST_QUERY_SESSION_KEY)
            : null;

        $form = $this->createForm(
            QuerySaveType::class,
            null === $savedQuery
                ? (null === $stashedQuery ? null : ['query' => (string) $stashedQuery])
                : [
                    'query' => $savedQuery->query,
                    'category' => $savedQuery->category,
                    'name' => $savedQuery->name,
                ],
        );
        $form->handleRequest($request);

        // A stored query is run as it was opened, until the editor is submitted, from which point on what was
        // typed is what runs.
        $query = $savedQuery?->query;

        if (
            null === $savedQuery
            && !$form->isSubmitted()
        ) {
            $query = null === $stashedQuery
                ? null
                : (string) $stashedQuery;
        }

        if ($form->isSubmitted()) {
            $query = null;

            if ($form->isValid()) {
                /** @var array{query: string, category: string, name: string} $data */
                $data = $form->getData();

                if (
                    SubmitButtons::clicked(
                        $form,
                        'submit_save',
                    )
                ) {
                    $stored = $this->queryService->save(
                        $data['name'],
                        $data['category'],
                        $data['query'],
                    );

                    return $this->redirectToRoute(
                        'query_show',
                        ['query' => $stored->id],
                    );
                }

                $query = $data['query'];
                $request->getSession()->set(
                    self::LAST_QUERY_SESSION_KEY,
                    $query,
                );
            }
        }

        $result = null;

        if (null !== $query) {
            try {
                $result = $this->queryService->execute($query);
            } catch (ORMException $e) {
                // Whatever the parser objected to is the only information about what is wrong with the query, so it
                // is reported on the field it was typed in.
                $form->get('query')->addError(new FormError($e->getMessage()));
                $query = null;
            }
        }

        $total = null === $result
            ? 0
            : count($result);
        $pageSize = Pagination::pageSize($pageSize);
        $totalPages = Pagination::totalPages(
            $total,
            $pageSize,
        );
        $page = min(
            Pagination::page($page),
            $totalPages,
        );
        $result = null === $result
            ? null
            : array_slice(
                $result,
                ($page - 1) * $pageSize,
                $pageSize,
            );

        return $this->render(
            'register/query/index.html.twig',
            [
                'resultTotal' => $total,
                'currentPage' => $page,
                'totalPages' => $totalPages,
                'pageSize' => $pageSize,
                'paginationRoute' => null === $savedQuery ? 'query_index' : 'query_show',
                'paginationRouteParams' => null === $savedQuery
                    ? []
                    : ['query' => $savedQuery->id],
                'form' => $form,
                'export_form' => $this->createForm(
                    QueryExportType::class,
                    [
                        'query' => $query,
                        'name' => null === $savedQuery
                            ? null
                            : $savedQuery->category . ' - ' . $savedQuery->name,
                    ],
                ),
                'entities' => $this->queryService->getEntities(),
                'saved_queries' => $this->queryService->getSavedQueries(),
                'current_query' => $savedQuery,
                'result' => $result,
            ],
            // The actions this serves declare RendersOnSuccess, because a query returns its result on this page, so
            // a rejected submission must set the status here. The parser's error is added to the form above, after
            // validity was first read, which is why validity is read again.
            $this->rejectedSubmission($form),
        );
    }

    /**
     * The result of a query as a file to download.
     *
     * @param array{query: string, name: ?string, type: string} $data
     */
    private function export(array $data): Response
    {
        try {
            $result = $this->queryService->execute($data['query']);
        } catch (ORMException $e) {
            $this->addFlash(
                'danger',
                $e->getMessage(),
            );

            return $this->redirectToRoute('query_index');
        }

        // A stored query's name is free text and ends up in a filename, where a path separator is not allowed.
        $name = str_replace(
            [
                '/',
                '\\',
            ],
            '-',
            $data['name'] ?: 'query',
        );

        $response = $this->render(
            'register/query/export.csv.twig',
            ['result' => $result],
        );
        $response->headers->set(
            'Content-Type',
            'text/csv; charset=UTF-8',
        );
        $response->headers->set(
            'Content-Disposition',
            HeaderUtils::makeDisposition(
                HeaderUtils::DISPOSITION_ATTACHMENT,
                $name . '.csv',
                'query.csv',
            ),
        );

        return $response;
    }
}
