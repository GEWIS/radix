<?php

declare(strict_types=1);

namespace App\Twig\Components\Register;

use App\Entity\Register\MailingList;
use App\Entity\User\Enums\UserRoles;
use App\Repository\Register\MailingListRepository;
use App\Twig\Components\Application\AbstractDoctrinePaginatedOverview;
use Doctrine\ORM\Tools\Pagination\Paginator;
use Override;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveProp;

/**
 * Every mailing list the association keeps, searchable by name or by either description.
 *
 * @extends AbstractDoctrinePaginatedOverview<MailingList>
 */
#[AsLiveComponent(
    name: 'Register:MailingListOverview',
    template: 'components/Register/MailingListOverview.html.twig',
)]
#[IsGranted(UserRoles::RegisterReadOnly->value)]
final class MailingListOverview extends AbstractDoctrinePaginatedOverview
{
    #[LiveProp(
        writable: true,
        url: true,
        onUpdated: 'onSearchUpdated',
    )]
    public string $search = '';

    public function __construct(private readonly MailingListRepository $mailingListRepository)
    {
    }

    public function onSearchUpdated(): void
    {
        $this->resetToFirstPage();
    }

    /**
     * @return list<MailingList>
     */
    public function getLists(): array
    {
        return $this->getRows();
    }

    /**
     * The subscription count per list name, for the overview's Subscribers column.
     *
     * @return array<string, int>
     */
    public function getSubscriberCounts(): array
    {
        return $this->mailingListRepository->subscriberCounts();
    }

    /**
     * @return list<mixed>
     */
    #[Override]
    protected function filterKey(): array
    {
        return [$this->search];
    }

    /**
     * @return Paginator<MailingList>
     */
    #[Override]
    protected function createPaginator(
        int $page,
        int $pageSize,
    ): Paginator {
        return $this->mailingListRepository->paginateForOverview(
            $this->search,
            $page,
            $pageSize,
        );
    }
}
