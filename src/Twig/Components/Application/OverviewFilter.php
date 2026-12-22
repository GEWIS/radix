<?php

declare(strict_types=1);

namespace App\Twig\Components\Application;

use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;
use Twig\Markup;

/**
 * The filter panel of a paginated overview: one search field bound to a model, plus `fields` for the other filter
 * columns. The binding belongs to the live component around this: `model` is the full `data-model` value.
 */
#[AsTwigComponent(
    name: 'Application:OverviewFilter',
    template: 'components/Application/OverviewFilter.html.twig',
)]
final class OverviewFilter
{
    public string $id;

    public string $placeholder;

    public string $model = 'debounce(300)|search';

    public string $value = '';

    public ?string $label = null;

    public string $searchClass = 'col-12';

    /**
     * The other filter columns, captured `{% set %}` markup: a block would render in this component's own context
     * and could not read the surrounding live component's properties.
     */
    public Markup|string $fields = '';
}
