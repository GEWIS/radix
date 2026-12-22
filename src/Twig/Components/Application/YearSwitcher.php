<?php

declare(strict_types=1);

namespace App\Twig\Components\Application;

use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;

/**
 * Year navigation for a list that is grouped by year: previous and next arrows beside a dropdown of the years that
 * have content. Year 0 is the "undated" bucket (items without a start date), so it is labelled instead of shown as a
 * range.
 *
 * <twig:Application:YearSwitcher :years="years" :year="year" route="activity/archive" />
 *
 * `route` receives the current query string with only `year` replaced, so the other filters survive a year change.
 */
#[AsTwigComponent(
    name: 'Application:YearSwitcher',
    template: 'components/Application/YearSwitcher.html.twig',
)]
final class YearSwitcher
{
    /**
     * The years that have content.
     *
     * @var list<int>
     */
    public array $years = [];

    /** The selected year; null is "no year selected", which the dropdown labels as all years or upcoming. */
    public ?int $year = null;

    /** The route the arrows and the dropdown link to. */
    public string $route;

    /** Adds an "Upcoming" entry to the dropdown; it links to `upcomingRoute`, or `route` when that is null. */
    public bool $upcoming = false;

    public ?string $upcomingRoute = null;

    /** Adds an "All years" entry to the dropdown; ignored when `upcoming` is true. */
    public bool $allYears = true;
}
