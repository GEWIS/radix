<?php

declare(strict_types=1);

namespace App\Twig\Components\Application;

use App\Attribute\Application\ReadOnlySafe;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\DefaultActionTrait;

/**
 * The other way a list gets longer: a public overview shows the first {@see STEP} of something and adds more when the
 * reader asks, rather than cutting the list into numbered pages.
 *
 * Sibling to {@see AbstractPaginatedOverview} and deliberately not the same thing. Pagination is for a surface a reader
 * works through, where the page number is worth a URL and worth jumping between; this is for a surface a reader
 * browses, where there is no page to link to and asking for more never takes anything away.
 *
 * Only the step is shared. How the rows are fetched is not, and should not be: the album overview windows after
 * loading because per-album visibility is voter-controlled, and the course overview fetches one row more than it
 * displays because its filters are `HAVING` clauses that a count would have to group the whole table for. What
 * every one of them had in common was a page size of its own and the same three lines to grow it.
 */
abstract class AbstractInfiniteScrollOverview
{
    use DefaultActionTrait;

    /**
     * How many rows a reader starts with, and how many more each request for more adds.
     *
     * The default step for every overview. Every grid on the site is one, two, three or four columns wide, so a step
     * has to divide by twelve to leave no half-finished row at any breakpoint; twenty-four is the one of those that
     * still fills six rows of the widest grid. An overview that is not a grid overrides the constant and
     * {@see self::stepSize()}.
     */
    public const int STEP = 24;

    /** Not client-writable: it is passed in the signed props, so a crafted request cannot ask for the whole archive. */
    #[LiveProp]
    public int $limit = self::STEP;

    /**
     * Whether asking for more would return any further rows. Each overview knows this its own way, and some of them
     * cannot determine it with a count.
     */
    abstract public function hasMore(): bool;

    #[LiveAction]
    #[ReadOnlySafe]
    public function loadMore(): void
    {
        $this->limit += $this->stepSize();
    }

    /**
     * The number of rows each request for more adds, overridable by an overview that is not a grid.
     */
    protected function stepSize(): int
    {
        return self::STEP;
    }
}
