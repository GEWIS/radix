<?php

declare(strict_types=1);

namespace App\Entity\Application\Enums;

/**
 * The variant map: which {@see ImageVariant}s (and at what WebP quality) to pre-generate for a given consumer role.
 *
 * A role is finer-grained than a {@see StorageNamespace} on purpose. Company logos and banners share the
 * `career/{id}/images` namespace but need different renditions (small near-lossless logos versus a banner at the exact
 * box its format is shown in), which a namespace alone cannot express.
 */
enum ImageProfile: string
{
    /** Album photo originals: the full width-fit ladder for grid, lightbox and deep zoom. */
    case AlbumPhoto = 'album-photo';

    /** Generated album cover mosaics: the cover crops. */
    case AlbumCover = 'album-cover';

    /**
     * Organ images: the width-fit ladder, because a body chooses the crop itself and what is stored already has the
     * shape it will be shown in. The same ladder serves the uploaded original, which the crop is chosen on.
     */
    case OrganImage = 'organ-image';

    /** Company logos: small renditions at near-lossless quality (flat colour/text smears under lossy). */
    case CompanyLogo = 'company-logo';

    /** Company banner-package images: the leaderboard box, and twice it for a denser screen. */
    case CompanyBannerLeaderboard = 'company-banner-leaderboard';

    /** Company banner-package images: the billboard box, and twice it for a denser screen. */
    case CompanyBannerBillboard = 'company-banner-billboard';

    /** Images embedded in custom pages/markdown. */
    case PageImage = 'page-image';

    /** Images embedded in a company's or vacancy's description: the same width-fit ladder a page uses. */
    case CompanyContentImage = 'company-content-image';

    /** The share card drawn for an activity: already at the size it is served at. */
    case ActivityShare = 'activity-share';

    /**
     * Default WebP quality for photographic content. The Sprint-1 A/B test may retune it (80 to 90).
     */
    private const int PHOTO_QUALITY = 85;

    /** Near-lossless quality for flat colour / text (true lossless needs the vips-driver encoder). */
    private const int FLAT_QUALITY = 100;

    /**
     * The variants to pre-generate for this profile.
     *
     * @return non-empty-list<ImageVariant>
     */
    public function variants(): array
    {
        return match ($this) {
            self::AlbumPhoto => [
                ImageVariant::W320,
                ImageVariant::W640,
                ImageVariant::W960,
                ImageVariant::W1280,
                ImageVariant::W1920,
                ImageVariant::W2560,
            ],
            self::AlbumCover => [
                ImageVariant::Cover,
                ImageVariant::Cover2x,
            ],
            self::OrganImage => [
                ImageVariant::W320,
                ImageVariant::W640,
                ImageVariant::W960,
                ImageVariant::W1280,
            ],
            self::CompanyLogo => [
                ImageVariant::W320,
                ImageVariant::W640,
            ],
            self::CompanyBannerLeaderboard => [
                ImageVariant::Leaderboard,
                ImageVariant::Leaderboard2x,
            ],
            self::CompanyBannerBillboard => [
                ImageVariant::Billboard,
                ImageVariant::Billboard2x,
            ],
            self::PageImage, self::CompanyContentImage => [
                ImageVariant::W320,
                ImageVariant::W640,
                ImageVariant::W960,
                ImageVariant::W1280,
                ImageVariant::W1920,
            ],
            self::ActivityShare => [ImageVariant::Share],
        };
    }

    /**
     * The WebP quality to encode this profile's variants at.
     */
    public function webpQuality(): int
    {
        return match ($this) {
            self::CompanyLogo, self::ActivityShare => self::FLAT_QUALITY,
            default => self::PHOTO_QUALITY,
        };
    }
}
