<?php

declare(strict_types=1);

namespace App\Twig\Components\Register;

use Symfony\Component\Form\FormView;
use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;

/**
 * Picks a single member by name: the text field only feeds the autocomplete, and the hidden membership number
 * beside it is the value the form submits. `field` is the `MemberLookupType` view, with its `name` and `lidnr`
 * children; `label` names both the field and its placeholder.
 */
#[AsTwigComponent(
    name: 'Register:MemberLookup',
    template: 'components/Register/MemberLookup.html.twig',
)]
final class MemberLookup
{
    public FormView $field;

    public string $label;
}
