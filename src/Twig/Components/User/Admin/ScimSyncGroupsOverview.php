<?php

declare(strict_types=1);

namespace App\Twig\Components\User\Admin;

use App\Entity\User\Enums\UserRoles;
use App\Security\User\SudoVoter;
use App\Service\Scim\ScimSyncStatusProvider;
use App\Twig\Components\Application\AbstractPaginatedOverview;
use App\Twig\Components\Application\GroupOverviewSortTrait;
use App\ViewModel\Application\ResultPage;
use App\ViewModel\Scim\ScimSyncGroupRow;
use Override;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;

use function array_filter;
use function array_slice;
use function array_values;
use function ceil;
use function count;
use function max;
use function mb_stripos;
use function min;
use function strcasecmp;
use function usort;

/**
 * The association-wide groups as the sync page paginates them: every group the sync produces,
 * whether or not the first push has reached it, with a name search and a sort by name or by the
 * newest push. The list is the sync's own output rather than a query over stored rows, so the
 * page is sliced in PHP: the source takes no offset and a group the sync has not pushed has no
 * row to select.
 *
 * @extends AbstractPaginatedOverview<ScimSyncGroupRow>
 */
#[AsLiveComponent(
    name: 'User:Admin:ScimSyncGroupsOverview',
    template: 'components/User/Admin/ScimSyncGroupsOverview.html.twig',
)]
#[IsGranted(UserRoles::Admin->value)]
#[IsGranted(SudoVoter::ATTRIBUTE)]
final class ScimSyncGroupsOverview extends AbstractPaginatedOverview
{
    use GroupOverviewSortTrait;

    public function __construct(
        private readonly ScimSyncStatusProvider $statusProvider,
    ) {
    }

    /**
     * @return list<ScimSyncGroupRow>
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

    #[Override]
    protected function fetchPage(
        int $page,
        int $pageSize,
    ): ResultPage {
        $rows = $this->matchingRows();
        $total = count($rows);
        $page = max(
            1,
            min(
                $page,
                max(
                    1,
                    (int) ceil(
                        $total / $pageSize,
                    ),
                ),
            ),
        );

        return new ResultPage(
            array_slice(
                $rows,
                ($page - 1) * $pageSize,
                $pageSize,
            ),
            $total,
        );
    }

    /**
     * The rows as they stand on the page: searched, then sorted.
     *
     * @return list<ScimSyncGroupRow>
     */
    private function matchingRows(): array
    {
        $rows = $this->statusProvider->associationWideGroups();

        if ('' !== $this->search) {
            $rows = array_values(array_filter(
                $rows,
                fn (ScimSyncGroupRow $row): bool => false !== mb_stripos(
                    $row->displayName,
                    $this->search,
                ),
            ));
        }

        $direction = 'desc' === $this->direction
            ? -1
            : 1;
        $sort = $this->effectiveSort();

        usort(
            $rows,
            fn (ScimSyncGroupRow $a, ScimSyncGroupRow $b): int => match ($sort) {
                'synced' => $this->compareSynced(
                    $a,
                    $b,
                    $direction,
                ),
                default => $direction * strcasecmp(
                    $a->displayName,
                    $b->displayName,
                ),
            },
        );

        return $rows;
    }

    private function compareSynced(
        ScimSyncGroupRow $a,
        ScimSyncGroupRow $b,
        int $direction,
    ): int {
        // A group the sync has never pushed sorts after every pushed one, in either direction.
        return match (true) {
            null === $a->scimSyncedAt
                && null === $b->scimSyncedAt => 0,
            null === $a->scimSyncedAt => 1,
            null === $b->scimSyncedAt => -1,
            default => $direction * ($a->scimSyncedAt <=> $b->scimSyncedAt),
        };
    }
}
