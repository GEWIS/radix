<?php

declare(strict_types=1);

namespace App\Twig\Components\Photo;

use DateTimeImmutable;
use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;

/**
 * The date range shown under an album's name on album pages and cards. Renders nothing unless both the begin and
 * the end date are set, matching the partial it replaces.
 */
#[AsTwigComponent(
    name: 'Photo:AlbumDates',
    template: 'components/Photo/AlbumDates.html.twig',
)]
final class AlbumDates
{
    public ?DateTimeImmutable $startDateTime = null;

    public ?DateTimeImmutable $endDateTime = null;
}
