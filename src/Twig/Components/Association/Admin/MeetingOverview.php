<?php

declare(strict_types=1);

namespace App\Twig\Components\Association\Admin;

use App\Entity\Register\Enums\MeetingTypes;
use App\Entity\User\Enums\UserRoles;
use App\Repository\Association\MeetingRepository;
use App\Twig\Components\Application\AbstractPaginatedOverview;
use App\ViewModel\Application\ResultPage;
use App\ViewModel\Association\MeetingOverviewRow;
use App\ViewModel\Association\MeetingStatus;
use Override;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveProp;

use function array_map;

/**
 * The board's index of the meetings it manages: every meeting with its decision count, whether it has minutes,
 * and the state its outcome is in, paged through.
 *
 * The type tabs live in the page header and link here with the type in the query string, which the `type` prop
 * reads; with no type in the query string the list leaves the virtual meetings out. There is no search of its
 * own, which is why the page header carries the tabs rather than a filter panel.
 *
 * @extends AbstractPaginatedOverview<MeetingOverviewRow>
 */
#[AsLiveComponent(
    name: 'Association:Admin:MeetingOverview',
    template: 'components/Association/Admin/MeetingOverview.html.twig',
)]
#[IsGranted(UserRoles::Board->value)]
final class MeetingOverview extends AbstractPaginatedOverview
{
    #[LiveProp(
        writable: true,
        url: true,
        onUpdated: 'onFilterUpdated',
    )]
    public ?string $type = null;

    public function __construct(private readonly MeetingRepository $meetingRepository)
    {
    }

    public function onFilterUpdated(): void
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
            $this->type,
        ];
    }

    /**
     * The repository returns its own row shape rather than a `Paginator`, with a decision count and whether minutes
     * exist alongside each meeting, which is why this is the plain overview rather than the Doctrine one.
     *
     * @return ResultPage<MeetingOverviewRow>
     */
    #[Override]
    protected function fetchPage(
        int $page,
        int $pageSize,
    ): ResultPage {
        $result = $this->meetingRepository->paginateForOverview(
            MeetingTypes::tryFrom((string) $this->type),
            null,
            $page,
            $pageSize,
            excludeVirtual: true,
        );

        return new ResultPage(
            array_map(
                static fn (array $item): MeetingOverviewRow => new MeetingOverviewRow(
                    $item[0],
                    $item[1],
                    $item[2] > 0,
                    MeetingStatus::derive(
                        $item[0]->date,
                        $item[1] > 0,
                        $item[2] > 0,
                    ),
                ),
                $result['items'],
            ),
            $result['total'],
        );
    }
}
