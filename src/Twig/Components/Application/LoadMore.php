<?php

declare(strict_types=1);

namespace App\Twig\Components\Application;

use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;

/**
 * The "load more" footer of an infinite-scroll overview: a button that calls the `loadMore` action of the live
 * component it sits in, plus the sentinel the scroll controller watches. Renders nothing when there is nothing
 * left to load.
 */
#[AsTwigComponent(
    name: 'Application:LoadMore',
    template: 'components/Application/LoadMore.html.twig',
)]
final class LoadMore
{
    public bool $hasMore;
}
