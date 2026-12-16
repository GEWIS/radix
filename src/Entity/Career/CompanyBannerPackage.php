<?php

declare(strict_types=1);

namespace App\Entity\Career;

use App\Entity\Career\Enums\CompanyBannerFormats;
use App\Entity\Career\Enums\CompanyPackageTypes;
use App\Repository\Career\CompanyBannerPackageRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Entity;
use Override;

/**
 * A banner is the strip of advertising that runs between the news items on the home page and on the career page, in
 * one of the two sizes {@see CompanyBannerFormats} describes. The committee sets a banner directly.
 */
#[Entity(repositoryClass: CompanyBannerPackageRepository::class)]
class CompanyBannerPackage extends CompanyPackage
{
    /**
     * The size the banner was bought in, which is the box every image on this package has to fit exactly.
     */
    #[Column(
        type: Types::STRING,
        enumType: CompanyBannerFormats::class,
    )]
    public CompanyBannerFormats $format = CompanyBannerFormats::Leaderboard;

    /**
     * The banner's image URL.
     */
    #[Column(
        type: Types::STRING,
        nullable: true,
    )]
    private ?string $image = null;

    public function getImage(): ?string
    {
        return $this->image;
    }

    public function setImage(string $image): void
    {
        $this->image = $image;
    }

    #[Override]
    public function getType(): CompanyPackageTypes
    {
        return CompanyPackageTypes::Banner;
    }
}
