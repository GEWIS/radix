<?php

declare(strict_types=1);

namespace App\Twig\Components\User\Admin;

use App\Entity\User\Enums\UserRoles;
use App\Entity\User\ExternalApp;
use App\Repository\User\ExternalAppRepository;
use App\Twig\Components\Application\AbstractPaginatedOverview;
use App\ViewModel\Application\ResultPage;
use Override;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveProp;

/**
 * The external applications that may authenticate members, searchable by application and paged through.
 *
 * Behind the same gate as the controller that hosts the page: an application is administered by the administrators
 * of the installation, and retiring one is done by disabling it or setting an expiry rather than deleting it.
 *
 * @extends AbstractPaginatedOverview<ExternalApp>
 */
#[AsLiveComponent(
    name: 'User:Admin:ExternalAppOverview',
    template: 'components/User/Admin/ExternalAppOverview.html.twig',
)]
#[IsGranted(
    attribute: UserRoles::Admin->value,
    message: 'You are not allowed to administer external applications.',
)]
final class ExternalAppOverview extends AbstractPaginatedOverview
{
    #[LiveProp(
        writable: true,
        url: true,
        onUpdated: 'onSearchUpdated',
    )]
    public string $search = '';

    public function __construct(private readonly ExternalAppRepository $externalAppRepository)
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
     * @return ResultPage<ExternalApp>
     */
    #[Override]
    protected function fetchPage(
        int $page,
        int $pageSize,
    ): ResultPage {
        $result = $this->externalAppRepository->findPage(
            $this->search,
            $page,
            $pageSize,
        );

        /** @var list<ExternalApp> $items */
        $items = $result['items'];

        return new ResultPage(
            $items,
            $result['total'],
        );
    }
}
