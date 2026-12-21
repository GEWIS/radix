<?php

declare(strict_types=1);

namespace App\Twig\Components\Association;

use App\Entity\Association\Authorization;
use App\Entity\User\Enums\UserRoles;
use App\Repository\Association\AuthorizationRepository;
use App\Twig\Components\Application\AbstractPaginatedOverview;
use App\ViewModel\Application\ResultPage;
use Closure;
use Override;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveProp;

/**
 * The valid and revoked authorizations of one meeting, each in its own table with its own page.
 *
 * The meeting number comes from the URL; the page passes the newest GMM as the default when the URL names none,
 * and the page header links between the meetings. The search narrows both tables at once and restarts both pages.
 *
 * @extends AbstractPaginatedOverview<Authorization>
 */
#[AsLiveComponent(
    name: 'Association:AuthorizationOverview',
    template: 'components/Association/AuthorizationOverview.html.twig',
)]
#[IsGranted(UserRoles::Board->value)]
final class AuthorizationOverview extends AbstractPaginatedOverview
{
    #[LiveProp]
    public int $number;

    #[LiveProp(
        writable: true,
        url: true,
        onUpdated: 'onFilterUpdated',
    )]
    public string $search = '';

    public function __construct(private readonly AuthorizationRepository $authorizationRepository)
    {
        // The page has always opened on 25 rows a page; the base class default is 10.
        $this->pageSize = 25;
    }

    public function onFilterUpdated(): void
    {
        $this->resetToFirstPage();
    }

    /**
     * @return array<string, Closure(int, int): ResultPage<Authorization>>
     */
    #[Override]
    protected function otherTables(): array
    {
        return [
            'revoked' => fn (int $page, int $pageSize): ResultPage => $this->fetchTable(
                true,
                $page,
                $pageSize,
            ),
        ];
    }

    /**
     * @return list<mixed>
     */
    #[Override]
    protected function filterKey(): array
    {
        return [
            $this->number,
            $this->search,
        ];
    }

    /**
     * @return ResultPage<Authorization>
     */
    #[Override]
    protected function fetchPage(
        int $page,
        int $pageSize,
    ): ResultPage {
        return $this->fetchTable(
            false,
            $page,
            $pageSize,
        );
    }

    /**
     * @return ResultPage<Authorization>
     */
    private function fetchTable(
        bool $revoked,
        int $page,
        int $pageSize,
    ): ResultPage {
        $result = $this->authorizationRepository->findPageByType(
            $this->number,
            $revoked,
            $this->search,
            $page,
            $pageSize,
        );

        return new ResultPage(
            $result['items'],
            $result['total'],
        );
    }
}
