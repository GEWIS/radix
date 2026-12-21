<?php

declare(strict_types=1);

namespace App\Twig\Components\Application;

use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;

/**
 * The badge naming a revision's status, plus a second badge naming the revision that is live instead when this one
 * is rejected or still under review. `live` is that revision's number, or null.
 */
#[AsTwigComponent(
    name: 'Application:RevisionStatusBadge',
    template: 'components/Application/RevisionStatusBadge.html.twig',
)]
final class RevisionStatusBadge
{
    /**
     * The status enum. Each domain declares its own `badgeClass()`; there is no shared interface, hence `mixed`.
     */
    public mixed $status;

    public ?int $live = null;
}
