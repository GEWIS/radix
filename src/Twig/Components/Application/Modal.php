<?php

declare(strict_types=1);

namespace App\Twig\Components\Application;

use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;

/**
 * The Bootstrap modal shell: the backdrop, the dialog sizing and the header with its close button. Pass `title`,
 * `body` and `footer` through named slots (`<twig:block name="...">`) rather than explicit `{% block %}` overrides:
 * the component pre-lexer keeps an explicit block body as raw source, so component tags inside it do not compile.
 * A modal that wraps the body and footer in a `<form>` overrides the `content` slot, which replaces both while the
 * header stays. `centered`, `scrollable` and `size` adjust the `modal-dialog` classes, and Stimulus attributes pass
 * through to the root element.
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

    public string $size = '';
}
