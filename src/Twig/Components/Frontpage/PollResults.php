<?php

declare(strict_types=1);

namespace App\Twig\Components\Frontpage;

use App\Entity\Frontpage\Poll;
use App\Entity\Frontpage\PollOption;
use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;

/**
 * Poll results as one row per option with its share of the votes, a chosen marker and a leading marker. The totals
 * come from the options themselves, so answers that have since been anonymised still count.
 *
 * <twig:Frontpage:PollResults :poll="poll" />
 *
 * Pass `chosen` (the option this reader gave, or null) to mark their own answer, `limit` to show only the most
 * answered options, and `compact` for the tighter row without vote counts or the closing total line.
 */
#[AsTwigComponent(
    name: 'Frontpage:PollResults',
    template: 'components/Frontpage/PollResults.html.twig',
)]
final class PollResults
{
    public Poll $poll;

    public ?PollOption $chosen = null;

    public ?int $limit = null;

    public bool $compact = false;
}
