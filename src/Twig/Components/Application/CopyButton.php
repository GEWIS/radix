<?php

declare(strict_types=1);

namespace App\Twig\Components\Application;

use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;

/**
 * A button that copies `text` to the clipboard. With `label` the button shows `icon` and the label and swaps the
 * label for `copiedLabel` for a moment after copying; without one it copies silently, because replacing the
 * button's own content would remove the icon. `title` names the icon-only button for screen readers and the tooltip.
 */
#[AsTwigComponent(
    name: 'Application:CopyButton',
    template: 'components/Application/CopyButton.html.twig',
)]
final class CopyButton
{
    public string $text;

    public string $label = '';

    public string $icon = '';

    public string $copiedLabel = '';

    public string $variant = 'primary';

    public bool $outline = false;

    public string $size = '';

    public string $title = '';
}
