<?php

declare(strict_types=1);

namespace App\Twig\Components\Application;

use Symfony\Component\Form\FormView;
use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;

/**
 * The edit screen of one label: the label's name in a form, with Save and Cancel. Every domain that manages labels
 * (activities, bodies, career vacancies) edits them through this same screen; only the form and the route the
 * Cancel button returns to differ per domain. It renders the edit panel only; the heading and the breadcrumbs
 * stay with the calling page.
 */
#[AsTwigComponent(
    name: 'Application:LabelForm',
    template: 'components/Application/LabelForm.html.twig',
)]
final class LabelForm
{
    public FormView $form;

    /** The route the Cancel button links to, which is the domain's label index. */
    public string $cancelRoute;
}
