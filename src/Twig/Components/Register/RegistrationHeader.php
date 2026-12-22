<?php

declare(strict_types=1);

namespace App\Twig\Components\Register;

use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;
use Twig\Markup;

/**
 * The opening panel of the registration, renewal and checkout pages: a title, the page's own intro text, optional
 * details below it, and a fixed contact footer.
 *
 * `headerTitle` has no default on purpose: a default would be inherited by the renewal and checkout pages, which
 * are not about becoming a member. `intro` and `details` are captured `{% set %}` markup: a component's blocks
 * render in the component's own context and cannot read the surrounding page's variables.
 */
#[AsTwigComponent(
    name: 'Register:RegistrationHeader',
    template: 'components/Register/RegistrationHeader.html.twig',
)]
final class RegistrationHeader
{
    public string $headerTitle;

    public Markup|string $intro = '';

    public Markup|string $details = '';
}
