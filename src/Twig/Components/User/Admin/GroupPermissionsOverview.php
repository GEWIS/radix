<?php

declare(strict_types=1);

namespace App\Twig\Components\User\Admin;

use App\Entity\Association\Body;
use App\Entity\User\Enums\UserRoles;
use App\Repository\Association\BodyRepository;
use App\Repository\User\GroupPermissionRepository;
use App\Twig\Components\Application\AbstractPaginatedOverview;
use App\ViewModel\Application\ResultPage;
use Override;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;

use function iterator_to_array;

/**
 * The bodies the administration allowed to manage association-wide groups, paged through the live
 * component instead of route links. The toggle forms post to the permission action and reload the page.
 *
 * @extends AbstractPaginatedOverview<Body>
 */
#[AsLiveComponent(
    name: 'User:Admin:GroupPermissionsOverview',
    template: 'components/User/Admin/GroupPermissionsOverview.html.twig',
)]
#[IsGranted(UserRoles::GroupAdmin->value)]
#[IsGranted(UserRoles::Admin->value)]
final class GroupPermissionsOverview extends AbstractPaginatedOverview
{
    public function __construct(
        private readonly BodyRepository $bodyRepository,
        private readonly GroupPermissionRepository $groupPermissionRepository,
    ) {
    }

    /**
     * @return list<int>
     */
    public function getAllowedBodyIds(): array
    {
        return $this->groupPermissionRepository->findAllowedBodyIds();
    }

    /**
     * @return ResultPage<Body>
     */
    #[Override]
    protected function fetchPage(
        int $page,
        int $pageSize,
    ): ResultPage {
        $paginator = $this->bodyRepository->paginateBodies(
            null,
            false,
            $page,
            $pageSize,
        );

        return new ResultPage(
            iterator_to_array(
                $paginator->getIterator(),
                false,
            ),
            $paginator->count(),
        );
    }
}
