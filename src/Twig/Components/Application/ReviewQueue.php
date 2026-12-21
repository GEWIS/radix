<?php

declare(strict_types=1);

namespace App\Twig\Components\Application;

use App\ViewModel\Application\ReviewQueueRow;
use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;

/**
 * The review queue a module's approvals page lists. Every module's queue shows the same table of what is waiting,
 * who submitted it, which revision it is and where to look at it, so the queues render through this one component
 * rather than each writing out its own table.
 */
#[AsTwigComponent(
    name: 'Application:ReviewQueue',
    template: 'components/Application/ReviewQueue.html.twig',
)]
final class ReviewQueue
{
    public string $heading;

    /** @var list<ReviewQueueRow> */
    public array $rows = [];
}
