<?php

declare(strict_types=1);

namespace App\Twig\Components\Application;

use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;
use Twig\Markup;

/**
 * A confirmation that posts a form, for anything irreversible. `title`, `body` and `label` accept captured
 * `{% set %}` markup as well as a string; a capture arrives as a `Markup` and renders without escaping again.
 * `variant` and `outline` name the submit button's style, as {@see Button} does.
 */
#[AsTwigComponent(
    name: 'Application:ConfirmPostModal',
    template: 'components/Application/ConfirmPostModal.html.twig',
)]
final class ConfirmPostModal
{
    public string $id;

    public string $action;

    public string $token;

    public Markup|string $title;

    public Markup|string $body;

    public Markup|string $label;

    public string $variant;

    public bool $outline = false;

    /**
     * Hidden inputs the action needs beyond the token, as a map of name to value.
     *
     * @var array<string, string>
     */
    public array $fields = [];
}
