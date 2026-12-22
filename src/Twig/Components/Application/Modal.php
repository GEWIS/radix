<?php

declare(strict_types=1);

namespace App\Twig\Components\Application;

use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;

/**
 * The Bootstrap modal shell: the backdrop, the dialog sizing and the header with its close button. The body and
 * footer are blocks; a modal that wraps them in a `<form>` overrides the `content` block, which replaces both while
 * the header stays. `centered` and `scrollable` add the matching `modal-dialog` class, and Stimulus attributes
 * pass through to the root element.
 */
#[AsTwigComponent(
    name: 'Application:Modal',
    template: 'components/Application/Modal.html.twig',
)]
final class Modal
{
    public string $id;

    public string $title = '';

    public bool $centered = false;

    public bool $scrollable = false;
}
