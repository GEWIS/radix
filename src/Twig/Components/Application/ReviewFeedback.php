<?php

declare(strict_types=1);

namespace App\Twig\Components\Application;

use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;

/**
 * The review feedback panel beside an edit form. The caller leaves it out entirely when there is nothing to show,
 * so the form beside it takes the full width instead of leaving a gap.
 */
#[AsTwigComponent(
    name: 'Application:ReviewFeedback',
    template: 'components/Application/ReviewFeedback.html.twig',
)]
final class ReviewFeedback
{
    /**
     * @var list<object>
     */
    public array $comments;
}