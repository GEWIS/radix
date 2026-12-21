<?php

declare(strict_types=1);

namespace App\Twig\Components\Application;

use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;

/**
 * The design system's button: `variant` names the intent (`primary` is the GEWIS brand button, the rest are
 * Bootstrap's semantic colours, and an empty `variant` is a plain `btn`) and `outline`, `size`, `href` and
 * `disabled` adjust it. An `href` renders a link styled as a button; without one it renders a `<button>`.
 * `data-action`, `data-bs-toggle` and extra classes pass through.
 */
#[AsTwigComponent(
    name: 'Application:Button',
    template: 'components/Application/Button.html.twig',
)]
final class Button
{
    public string $variant = 'primary';

    public bool $outline = false;

    public string $size = '';

    public ?string $href = null;

    public string $type = 'button';

    public bool $disabled = false;
}
