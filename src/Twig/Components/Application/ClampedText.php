<?php

declare(strict_types=1);

namespace App\Twig\Components\Application;

use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;
use Twig\Markup;

/**
 * Text clamped to a number of lines behind a "Show more" toggle.
 */
#[AsTwigComponent(
    name: 'Application:ClampedText',
    template: 'components/Application/ClampedText.html.twig',
)]
final class ClampedText
{
    /**
     * Already rendered HTML from a trusted Markdown filter; not escaped. A captured `{% set %}` arrives as a
     * `Markup`.
     */
    public Markup|string $content;

    public int $lines = 3;

    public string $class = '';

    public string $lang = '';
}
