<?php

declare(strict_types=1);

namespace App\Twig\Components\User\Admin;

use App\Entity\User\ApiPrincipal;
use App\Entity\User\Enums\UserRoles;
use App\Service\User\ApiPrincipalService;
use App\Twig\Components\Application\AbstractPaginatedOverview;
use App\ViewModel\Application\ResultPage;
use Override;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveProp;

/**
 * The API principals that may read the database over the API, searchable by description or token and paged
 * through.
 *
 * Behind the same gate as the page that hosts it: a bearer token is a credential, so reading the list takes an
 * administrator as much as changing it does, and the register's administrator is named next to the association's
 * because a token is not the register.
 *
 * @extends AbstractPaginatedOverview<ApiPrincipal>
 */
#[AsLiveComponent(
    name: 'User:Admin:ApiPrincipalOverview',
    template: 'components/User/Admin/ApiPrincipalOverview.html.twig',
)]
#[IsGranted(
    new Expression(
        'is_granted("' . UserRoles::Admin->value . '") or is_granted("' . UserRoles::RegisterAdmin->value . '")',
    ),
)]
final class ApiPrincipalOverview extends AbstractPaginatedOverview
{
    #[LiveProp(
        writable: true,
        url: true,
        onUpdated: 'onSearchUpdated',
    )]
    public string $search = '';

    public function __construct(private readonly ApiPrincipalService $apiPrincipalService)
    {
    }

    public function onSearchUpdated(): void
    {
        $this->resetToFirstPage();
    }

    /**
     * @return list<mixed>
     */
    #[Override]
    protected function filterKey(): array
    {
        return [
            $this->search,
        ];
    }

    /**
     * @return ResultPage<ApiPrincipal>
     */
    #[Override]
    protected function fetchPage(
        int $page,
        int $pageSize,
    ): ResultPage {
        $result = $this->apiPrincipalService->paginate(
            $page,
            $pageSize,
            $this->search,
        );

        /** @var list<ApiPrincipal> $items */
        $items = $result['items'];

        return new ResultPage(
            $items,
            $result['total'],
        );
    }
}
