<?php

declare(strict_types=1);

namespace App\Twig\Components\Activity;

use App\Entity\Activity\Activity;
use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;

/**
 * The compact activity row the agenda panels list: the date badge, the activity's name, and the date range with
 * the location when the activity has one. Shared by the front page, the body page and the career page.
 */
#[AsTwigComponent(
    name: 'Activity:AgendaItem',
    template: 'components/Activity/AgendaItem.html.twig',
)]
final class AgendaItem
{
    public Activity $activity;
}
