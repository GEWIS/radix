<?php

declare(strict_types=1);

namespace App\Twig\Components\Application;

use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;

/**
 * Pages a panel through a set of things, one at a time, from its heading. Renders nothing for a set of one. The
 * controls call the live action `action` with the index to move to, which the component is free to wrap round.
 */
#[AsTwigComponent(
    name: 'Application:PanelPager',
    template: 'components/Application/PanelPager.html.twig',
)]
final class PanelPager
{
    public int $index;

    public int $total;

    public string $previousLabel;

    public string $nextLabel;

    public string $action = 'show';
}
