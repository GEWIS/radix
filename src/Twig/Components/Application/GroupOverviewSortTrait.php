<?php

declare(strict_types=1);

namespace App\Twig\Components\Application;

use App\Attribute\Application\ReadOnlySafe;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveArg;
use Symfony\UX\LiveComponent\Attribute\LiveProp;

use function in_array;

/**
 * The search and sort logic the administration's group overviews share: a name search and a
 * sort by name or by the newest push, with the direction toggle and the fallback sort both the
 * query and the PHP slicing use.
 */
trait GroupOverviewSortTrait
{
    private const array ALLOWED_SORTS = [
        'name',
        'synced',
    ];

    #[LiveProp(
        writable: true,
        url: true,
    )]
    public string $search = '';

    #[LiveProp(
        writable: true,
        url: true,
    )]
    public string $sort = 'name';

    #[LiveProp(
        writable: true,
        url: true,
    )]
    public string $direction = 'asc';

    /**
     * @return list<mixed>
     */
    protected function filterKey(): array
    {
        return [
            $this->search,
            $this->effectiveSort(),
            $this->direction,
        ];
    }

    #[LiveAction]
    #[ReadOnlySafe]
    public function toggleSort(
        #[LiveArg]
        string $column,
    ): void {
        if (
            !in_array(
                $column,
                self::ALLOWED_SORTS,
                true,
            )
        ) {
            return;
        }

        if ($this->sort === $column) {
            $this->direction = 'asc' === $this->direction
                ? 'desc'
                : 'asc';
        } else {
            $this->sort = $column;
            $this->direction = 'asc';
        }

        $this->resetToFirstPage();
    }

    /**
     * The sort the rows are actually ordered by: an unknown column falls back to the name, so a
     * stale URL never renders an unordered list.
     */
    protected function effectiveSort(): string
    {
        return in_array(
            $this->sort,
            self::ALLOWED_SORTS,
            true,
        )
            ? $this->sort
            : 'name';
    }
}
