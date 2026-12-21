<?php

declare(strict_types=1);

namespace App\Twig\Components\Photo;

use App\Entity\Photo\Album;
use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;

/**
 * The admin album card shown in the admin photo grids: cover, name with a Draft badge when unpublished, the date
 * range, the sub-album or photo count, and the manage/edit/delete button group.
 *
 * `subAlbumCount` and `photoCount` are the batched counts from the overview; when null the card falls back to the
 * lazy counts on the album.
 */
#[AsTwigComponent(
    name: 'Photo:AlbumCardAdmin',
    template: 'components/Photo/AlbumCardAdmin.html.twig',
)]
final class AlbumCardAdmin
{
    public Album $album;

    public ?int $subAlbumCount = null;

    public ?int $photoCount = null;
}
