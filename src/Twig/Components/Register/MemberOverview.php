<?php

declare(strict_types=1);

namespace App\Twig\Components\Register;

use App\Entity\Register\Enums\MemberFilter;
use App\Entity\Register\Member;
use App\Repository\Register\MemberRepository;
use App\Twig\Components\Application\AbstractDoctrinePaginatedOverview;
use Doctrine\ORM\Tools\Pagination\Paginator;
use Override;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveProp;

/**
 * The member register, filtered by the search text and by the state the record is in.
 *
 * The state comes from the tabs in the page header, which link here with the filter in the query string; the search
 * is typed into the list itself.
 *
 * @extends AbstractDoctrinePaginatedOverview<Member>
 */
#[AsLiveComponent(
    name: 'Register:MemberOverview',
    template: 'components/Register/MemberOverview.html.twig',
)]
final class MemberOverview extends AbstractDoctrinePaginatedOverview
{
    #[LiveProp(
        writable: true,
        url: true,
        onUpdated: 'onFilterUpdated',
    )]
    public string $search = '';

    #[LiveProp(
        url: true,
        onUpdated: 'onFilterUpdated',
    )]
    public string $filter = MemberFilter::Everyone->value;

    public function __construct(private readonly MemberRepository $memberRepository)
    {
    }

    public function onFilterUpdated(): void
    {
        $this->resetToFirstPage();
    }

    /**
     * @return list<Member>
     */
    public function getMembers(): array
    {
        return $this->getRows();
    }

    /**
     * @return list<mixed>
     */
    #[Override]
    protected function filterKey(): array
    {
        return [
            $this->search,
            $this->filter,
        ];
    }

    /**
     * @return Paginator<Member>
     */
    #[Override]
    protected function createPaginator(
        int $page,
        int $pageSize,
    ): Paginator {
        return $this->memberRepository->paginateForOverview(
            search: $this->search,
            filter: MemberFilter::tryFrom($this->filter) ?? MemberFilter::Everyone,
            page: $page,
            pageSize: $pageSize,
        );
    }
}
