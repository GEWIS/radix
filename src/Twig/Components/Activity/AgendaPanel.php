<?php

declare(strict_types=1);

namespace App\Twig\Components\Activity;

use App\Entity\Activity\Activity;
use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;
use Twig\Markup;

/**
 * The panel that lists upcoming activities: the heading, the agenda rows, and optionally an empty message, a note
 * body and a footer. Shared by the front page, the body page and the career page.
 *
 * `note` and `footer` are captured `{% set %}` markup, because a component's blocks render in the component's own
 * context and cannot read the surrounding template's variables (see Application:OverviewTable). `panelClass` and
 * `itemsClass` carry their leading space themselves, so the class attributes concatenate to exactly what the
 * hand-written panels rendered. `allUrl` also applies the flex classes that lay the heading link out at the end
 * of the heading row.
 */
#[AsTwigComponent(
    name: 'Activity:AgendaPanel',
    template: 'components/Activity/AgendaPanel.html.twig',
)]
final class AgendaPanel
{
    /** The already-translated heading text. */
    public string $heading;

    /** @var array<Activity> */
    public array $activities = [];

    /** The message rendered when `activities` is empty; nothing renders when this is null. */
    public ?string $emptyBody = null;

    /** A text body rendered under the items, as captured markup. */
    public Markup|string $note = '';

    /** The heading link's URL; setting it also lays the link out at the end of the heading row. */
    public ?string $allUrl = null;

    /** The heading link's label. */
    public ?string $allLabel = null;

    /** The panel footer's content, as captured markup. */
    public Markup|string $footer = '';

    /** Extra classes for the panel element, leading space included, e.g. ' mt-0'. */
    public string $panelClass = '';

    /** Extra classes for the panel-body that lists the items, leading space included, e.g. ' pb-0'. */
    public string $itemsClass = '';
}
