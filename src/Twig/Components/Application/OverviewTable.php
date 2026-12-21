<?php

declare(strict_types=1);

namespace App\Twig\Components\Application;

use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;
use Twig\Markup;

/**
 * The panel a paginated overview lists in: `table` when there are rows, the empty state when there are not, and
 * the pagination partial under the table. The page numbers and totals are the ones the overview's paging already
 * computed; the component renders them, it does not page.
 *
 * `table` is captured `{% set %}` markup: a component's blocks render in the component's own context and cannot
 * read the surrounding live component's properties. The component owns the `table-responsive` wrapper. Multi-word
 * props are written camelCase, because a hyphenated name arrives as a hyphenated key and matches no property.
 */
#[AsTwigComponent(
    name: 'Application:OverviewTable',
    template: 'components/Application/OverviewTable.html.twig',
)]
final class OverviewTable
{
    public int $page;

    public int $pageSize = 10;

    public int $totalPages;

    public int $totalCount;

    /** The panel heading, captured `{% set %}` markup like `table`; empty renders the panel without one. */
    public Markup|string $heading = '';

    public Markup|string $table = '';

    public string $emptyIcon = 'fa-inbox';

    public string $emptyTitle;

    public ?string $emptyBody = null;

    /** The name of a second paginated table; empty pages the table {@see self::$page} is on. */
    public string $tableName = '';

    /** Set for a plain page: the pagination then renders links instead of live actions. */
    public ?string $route = null;

    /** @var array<string, mixed> */
    public array $routeParams = [];
}
