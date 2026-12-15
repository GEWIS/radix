<?php

declare(strict_types=1);

namespace App\Entity\Photo;

use App\Entity\Application\Traits\IdentifiableTrait;
use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\JoinColumn;
use Doctrine\ORM\Mapping\OneToOne;

/**
 * The photo of the week for a given week.
 */
#[Entity]
class WeeklyPhoto
{
    use IdentifiableTrait;

    /**
     * The start date of the week the photo is based on.
     */
    #[Column(type: Types::DATE_IMMUTABLE)]
    public DateTimeImmutable $week;

    /**
     * The photo of the week.
     */
    #[OneToOne(
        targetEntity: Photo::class,
        inversedBy: 'weeklyPhoto',
    )]
    #[JoinColumn(
        name: 'photo_id',
        referencedColumnName: 'id',
        nullable: false,
    )]
    public Photo $photo;

    /**
     * Whether the photo of the week is hidden from visitors who are not logged in.
     */
    #[Column(type: Types::BOOLEAN)]
    public bool $hidden = false;
}
