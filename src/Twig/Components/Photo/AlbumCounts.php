<?php

declare(strict_types=1);

namespace App\Twig\Components\Photo;

use App\Entity\Photo\Album;
use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;

/**
 * The sub-album and photo count under an album's name on the album cards. `subAlbumCount` and `photoCount` are
 * the batched counts from the overview; when null the count falls back to the album's own lazy count.
 * `publishedOnly` counts published sub-albums only, which is what the public card needs, as drafts must not be
 * counted there.
 */
#[AsTwigComponent(
    name: 'Photo:AlbumCounts',
    template: 'components/Photo/AlbumCounts.html.twig',
)]
final class AlbumCounts
{
    public Album $album;

    public ?int $subAlbumCount = null;

    public ?int $photoCount = null;

    public bool $publishedOnly = false;
}
