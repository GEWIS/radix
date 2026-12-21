<?php

declare(strict_types=1);

namespace App\Twig\Components\Application;

use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;

/**
 * The centered block an empty list, search or filter falls back to: an icon, a title and an optional body.
 */
#[AsTwigComponent(
    name: 'Application:EmptyState',
    template: 'components/Application/EmptyState.html.twig',
)]
final class EmptyState
{
    /** The icon without its `fa-solid` prefix. */
    public string $icon = 'fa-inbox';

    public string $title;

    public ?string $body = null;
}
