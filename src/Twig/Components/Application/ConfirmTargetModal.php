<?php

declare(strict_types=1);

namespace App\Twig\Components\Application;

use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;
use Twig\Markup;

/**
 * One modal serves a whole table: the `modal-form-target` controller copies the address, the token and the name
 * from the trigger that opened it. Use this over {@see ConfirmPostModal} where a page would render one
 * confirmation per row. `variant` and `outline` name the submit button's style, as {@see Button} does.
 */
#[AsTwigComponent(
    name: 'Application:ConfirmTargetModal',
    template: 'components/Application/ConfirmTargetModal.html.twig',
)]
final class ConfirmTargetModal
{
    public string $id;

    public Markup|string $title;

    public Markup|string $body;

    public Markup|string $label;

    public string $variant;

    public bool $outline = false;
}
