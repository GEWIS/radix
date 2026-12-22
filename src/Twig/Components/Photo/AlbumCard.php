<?php

declare(strict_types=1);

namespace App\Twig\Components\Photo;

use App\Entity\Photo\Album;
use App\Entity\Photo\Enums\AlbumBadge;
use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;

/**
 * The public album card shown in the photo overview grids: cover, name with an optional New/Updated badge, the date
 * range and the sub-album or photo count.
 *
 * `subAlbumCount` and `photoCount` are the batched counts from the overview; when null the card falls back to the
 * lazy counts on the album.
 */
#[AsTwigComponent(
    name: 'Photo:AlbumCard',
    template: 'components/Photo/AlbumCard.html.twig',
)]
final class AlbumCard
{
    public Album $album;

    public ?AlbumBadge $badge = null;

    public ?int $subAlbumCount = null;

    public ?int $photoCount = null;
}
