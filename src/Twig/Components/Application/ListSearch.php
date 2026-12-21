<?php

declare(strict_types=1);

namespace App\Twig\Components\Application;

use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;

/**
 * The name filter of a plain list page: a GET form whose submit drops the page and size parameters, so a new
 * search starts at the first page instead of a page that no longer exists.
 */
#[AsTwigComponent(
    name: 'Application:ListSearch',
    template: 'components/Application/ListSearch.html.twig',
)]
final class ListSearch
{
    public string $search;

    public string $id;

    public string $placeholder;
}
