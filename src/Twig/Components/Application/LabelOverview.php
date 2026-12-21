<?php

declare(strict_types=1);

namespace App\Twig\Components\Application;

use App\Entity\Application\LabelInterface;
use Symfony\Component\Form\FormView;
use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;

/**
 * The label overview shared by every domain that manages labels (activities, bodies, career vacancies): the table
 * of labels with their usage count and the edit/retire/restore/remove actions, next to the panel that adds a new
 * label. It renders the tables only; the heading and the intro go in the page header of the calling page. The
 * domain supplies its own route names and CSRF token prefixes, so a rename in one domain is found by grepping
 * that domain rather than the shared template.
 */
#[AsTwigComponent(
    name: 'Application:LabelOverview',
    template: 'components/Application/LabelOverview.html.twig',
)]
final class LabelOverview
{
    /** @var list<array{label: LabelInterface, usage: int}> */
    public array $labels = [];

    /** The add-label form. */
    public FormView $form;

    public string $editRoute;

    public string $retireRoute;

    public string $restoreRoute;

    public string $deleteRoute;

    /** The CSRF token prefix of the retire action, suffixed with the label id. */
    public string $retireToken;

    /** The CSRF token prefix of the restore action, suffixed with the label id. */
    public string $restoreToken;

    /** The CSRF token prefix of the delete action, suffixed with the label id. */
    public string $deleteToken;
}
