<?php

declare(strict_types=1);

namespace App\Twig\Components\Association;

use App\Entity\User\Enums\UserRoles;
use App\Service\Association\QueryService;
use App\Twig\Components\Application\AbstractPaginatedOverview;
use App\ViewModel\Application\ResultPage;
use Override;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveProp;

use function array_slice;
use function array_values;
use function count;

/**
 * The result table of the saved-query page, paged through the live component rather than through route links.
 *
 * The query text is the only input kept in the component. The result stays in the database query and is fetched for
 * the page being rendered, so the unpaged rows are never serialized into the component snapshot.
 *
 * @extends AbstractPaginatedOverview<array<string, mixed>>
 */
#[AsLiveComponent(
    name: 'Association:QueryResult',
    template: 'components/Association/QueryResult.html.twig',
)]
#[IsGranted(UserRoles::RegisterReadOnly->value)]
final class QueryResult extends AbstractPaginatedOverview
{
    #[LiveProp]
    public string $query = '';

    public function __construct(private readonly QueryService $queryService)
    {
        // The query page has always opened on 25 rows a page; the base class default is 10.
        $this->pageSize = 25;
    }

    /**
     * @return list<mixed>
     */
    #[Override]
    protected function filterKey(): array
    {
        return [$this->query];
    }

    /**
     * @return ResultPage<array<string, mixed>>
     */
    #[Override]
    protected function fetchPage(
        int $page,
        int $pageSize,
    ): ResultPage {
        /** @var list<array<string, mixed>> $rows */
        $rows = array_values($this->queryService->execute($this->query));

        return new ResultPage(
            array_slice(
                $rows,
                ($page - 1) * $pageSize,
                $pageSize,
            ),
            count($rows),
        );
    }
}
