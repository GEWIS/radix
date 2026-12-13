<?php

declare(strict_types=1);

namespace App\Entity\User;

use App\Entity\Application\Traits\IdentifiableTrait;
use App\Entity\User\Enums\UserRoles;
use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\JoinColumn;
use Doctrine\ORM\Mapping\ManyToOne;

/**
 * @phpstan-type UserRoleGdprArrayType = array{
 *     role: value-of<UserRoles>,
 *     expiration: ?string,
 * }
 */
#[Entity]
class UserRole
{
    use IdentifiableTrait;

    /**
     * The membership number of the user with this role. A grant is made to one account and means nothing without it,
     * so it is withdrawn when the account goes.
     */
    #[ManyToOne(
        targetEntity: User::class,
        inversedBy: 'roles',
    )]
    #[JoinColumn(
        referencedColumnName: 'lidnr',
        nullable: false,
        onDelete: 'CASCADE',
    )]
    public User $lidnr;

    #[Column(
        type: Types::STRING,
        enumType: UserRoles::class,
    )]
    public UserRoles $role;

    /**
     * The date on which this role expires; null means invalid, and thus inactive.
     */
    #[Column(
        type: Types::DATETIME_IMMUTABLE,
        nullable: true,
    )]
    private ?DateTimeImmutable $expiration = null;

    public function getExpiration(): ?DateTimeImmutable
    {
        return $this->expiration;
    }

    public function setExpiration(DateTimeImmutable $expiration): void
    {
        $this->expiration = $expiration;
    }

    public function isActive(): bool
    {
        return null !== $this->expiration
            && (new DateTimeImmutable('now')) < $this->expiration;
    }

    /**
     * @return UserRoleGdprArrayType
     */
    public function toGdprArray(): array
    {
        return [
            'role' => $this->role->value,
            'expiration' => $this->getExpiration()?->format(DateTimeInterface::ATOM),
        ];
    }
}
