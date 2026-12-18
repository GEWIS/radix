<?php

declare(strict_types=1);

namespace App\Twig\Components\User\Admin;

use App\Entity\User\Enums\UserRoles;
use App\Entity\User\Group;
use App\Repository\User\GroupRepository;
use App\Security\User\SudoVoter;
use App\Twig\Components\Application\AbstractDoctrinePaginatedOverview;
use App\Twig\Components\Application\GroupOverviewSortTrait;
use Doctrine\ORM\Tools\Pagination\Paginator;
use Override;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveProp;

/**
 * The association-wide custom groups, the ones linked to no body, as the administration's groups
 * page paginates them: by name or by the newest push, with a name search.
 *
 * @extends AbstractDoctrinePaginatedOverview<Group>
 */
#[AsLiveComponent(
    name: 'User:Admin:GroupsOverview',
    template: 'components/User/Admin/GroupsOverview.html.twig',
)]
#[IsGranted(UserRoles::GroupAdmin->value)]
#[IsGranted(SudoVoter::ATTRIBUTE)]
final class GroupsOverview extends AbstractDoctrinePaginatedOverview
{
    use GroupOverviewSortTrait;

    /**
     * Whether the page may show the create control: the create form exists only under a sudo
     * grant, and the page passes it in.
     */
    #[LiveProp]
    public bool $mayCreate = false;

    public function __construct(
        private readonly GroupRepository $groupRepository,
    ) {
    }

    /**
     * @return list<Group>
     */
    public function getGroups(): array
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
            $this->effectiveSort(),
            $this->direction,
        ];
    }

    /**
     * @return Paginator<Group>
     */
    #[Override]
    protected function createPaginator(
        int $page,
        int $pageSize,
    ): Paginator {
        return $this->groupRepository->paginateUnlinked(
            $this->search,
            $this->effectiveSort(),
            $this->direction,
            $page,
            $pageSize,
        );
    }
}
