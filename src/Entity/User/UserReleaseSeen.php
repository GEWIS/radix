<?php

declare(strict_types=1);

namespace App\Entity\User;

use App\Entity\Application\Traits\IdentifiableTrait;
use App\Repository\User\UserReleaseSeenRepository;
use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\JoinColumn;
use Doctrine\ORM\Mapping\ManyToOne;
use Doctrine\ORM\Mapping\UniqueConstraint;

/**
 * The moment a member closed the overview for one released version. Only releases with highlighted changes are tracked;
 * the archive can show other releases without affecting the unread state.
 */
#[Entity(repositoryClass: UserReleaseSeenRepository::class)]
#[UniqueConstraint(columns: [
    'user_id',
    'releaseId',
])]
class UserReleaseSeen
{
    use IdentifiableTrait;

    #[ManyToOne(targetEntity: User::class)]
    #[JoinColumn(
        name: 'user_id',
        referencedColumnName: 'lidnr',
        nullable: false,
        onDelete: 'CASCADE',
    )]
    public private(set) User $user;

    #[Column(
        type: Types::STRING,
        length: 64,
    )]
    public private(set) string $releaseId;

    #[Column(type: Types::DATETIME_IMMUTABLE)]
    public private(set) DateTimeImmutable $seenAt;

    public function __construct(
        User $user,
        string $releaseId,
        DateTimeImmutable $seenAt,
    ) {
        $this->user = $user;
        $this->releaseId = $releaseId;
        $this->seenAt = $seenAt;
    }
}
