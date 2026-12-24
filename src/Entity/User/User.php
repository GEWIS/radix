<?php

declare(strict_types=1);

namespace App\Entity\User;

use App\Entity\Association\Member as MemberModel;
use App\Entity\Register\Enums\MembershipTypes;
use App\Entity\User\Enums\ColourVision;
use App\Entity\User\Enums\PhotoVisibility;
use App\Entity\User\Enums\UserRoles;
use App\Repository\User\UserRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\Id;
use Doctrine\ORM\Mapping\JoinColumn;
use Doctrine\ORM\Mapping\OneToMany;
use Doctrine\ORM\Mapping\OneToOne;
use Doctrine\ORM\Mapping\Table;
use Override;
use Symfony\Component\Security\Core\User\UserInterface;

use function array_map;
use function array_unique;

/**
 * @phpstan-import-type UserRoleGdprArrayType from UserRole as ImportedUserRoleGdprArrayType
 * @phpstan-import-type UserSettingsGdprArrayType from UserSettings as ImportedUserSettingsGdprArrayType
 * @phpstan-type UserGdprArrayType = array{
 *     roles: ImportedUserRoleGdprArrayType[],
 *     settings: ImportedUserSettingsGdprArrayType|null,
 * }
 */
#[Entity(repositoryClass: UserRepository::class)]
#[Table(name: '"User"')]
class User implements UserInterface
{
    /**
     * The membership number.
     */
    #[Id]
    #[Column(type: Types::INTEGER)]
    public int $lidnr;

    /**
     * The corresponding member for this user. An account exists only for as long as the member does: it is fetched
     * eagerly and typed non-nullable, so a row that outlived its member would break every page the account can reach.
     * The cascade removes the account, and with it everything attached to the account, in one statement.
     */
    #[OneToOne(
        targetEntity: MemberModel::class,
        fetch: 'EAGER',
    )]
    #[JoinColumn(
        name: 'lidnr',
        referencedColumnName: 'lidnr',
        nullable: false,
        onDelete: 'CASCADE',
    )]
    public MemberModel $member;

    /**
     * User roles.
     *
     * @var Collection<array-key, UserRole>
     */
    #[OneToMany(
        targetEntity: UserRole::class,
        mappedBy: 'lidnr',
        fetch: 'EAGER',
    )]
    private Collection $roles;

    /**
     * This member's settings and privacy preferences. As the inverse side of a one-to-one, Doctrine always loads this
     * eagerly (a proxy cannot represent "no row yet"), so the `User`-hydrating queries fetch-join it to avoid an N+1.
     * Null means "all defaults"; the null-safe `has*()` accessors below encode that.
     */
    #[OneToOne(
        targetEntity: UserSettings::class,
        mappedBy: 'user',
        cascade: [
            'persist',
            'remove',
        ],
    )]
    public ?UserSettings $settings = null;

    public function __construct()
    {
        $this->roles = new ArrayCollection();
    }

    /**
     * The `lidnr` of this user, generalised to `id`.
     */
    public function getId(): int
    {
        return $this->lidnr;
    }

    /**
     * A visual identifier that represents this user.
     *
     * @see UserInterface
     */
    #[Override]
    public function getUserIdentifier(): string
    {
        return (string) $this->lidnr;
    }

    /**
     * @see UserInterface
     *
     * @phpstan-return array<array-key, value-of<UserRoles>|string>
     */
    #[Override]
    public function getRoles(): array
    {
        $member = $this->member;
        if (MembershipTypes::Graduate === $member->type) {
            $baseRole = UserRoles::Graduate->value;
        } elseif ($member->isActive()) {
            $baseRole = UserRoles::ActiveMember->value;
        } else {
            $baseRole = UserRoles::Member->value;
        }

        $explicitRoles = array_map(
            static fn (UserRole $role) => $role->role->value,
            $this->roles->filter(static fn (UserRole $role): bool => $role->isActive())->getValues(),
        );

        $roles = [
            $baseRole,
            $member->getSelfRole(),
            ...$explicitRoles,
        ];

        // ROLE_BOARD is granted dynamically based on current board installations, mirroring how the membership-based
        // roles above are derived from `Member` state rather than `UserRole` rows.
        if ($member->isBoardMember()) {
            $roles[] = UserRoles::Board->value;
            $roles[] = UserRoles::RegisterMemberReadOnly->value;
        }

        // The register's own rights, granted for as long as a member is the secretary rather than written down
        // against their account. A serving secretary administers it; one who has been relieved but whose year is not
        // yet discharged keeps reading it, so the questions their report raises can still be answered.
        if ($member->isServingSecretary()) {
            $roles[] = UserRoles::RegisterAdmin->value;
        } elseif ($member->isReleasedButUndischargedSecretary()) {
            $roles[] = UserRoles::RegisterReadOnly->value;
        }

        return array_unique($roles);
    }

    /**
     * @return Collection<array-key, UserRole>
     */
    public function getRoleEntities(): Collection
    {
        return $this->roles;
    }

    /**
     * A human-readable name for this account.
     */
    public function getDisplayName(): string
    {
        return $this->member->getFullName();
    }

    /**
     * Whether this member has turned off the festive cosmetics. Defaults to false when no settings row exists yet.
     */
    public function hasDisabledCosmetics(): bool
    {
        return $this->settings->disableCosmetics ?? false;
    }

    /**
     * Which palette this member reviews a revision in. The default palette when no settings row exists yet.
     */
    public function getColourVision(): ColourVision
    {
        return $this->settings->colourVision ?? ColourVision::Default;
    }

    /**
     * Whether this member has hidden their year of birth. Defaults to false when no settings row exists yet.
     */
    public function hasHiddenYearOfBirth(): bool
    {
        return $this->settings->hideYearOfBirth ?? false;
    }

    /**
     * How much of this member's tagged-photo collection is hidden. Defaults to hiding only the photos they select
     * (nothing, until they pick some) when no settings row exists yet.
     */
    public function getPhotoVisibility(): PhotoVisibility
    {
        return $this->settings->photoVisibility ?? PhotoVisibility::HideSelected;
    }

    /**
     * @return UserGdprArrayType
     */
    public function toGdprArray(): array
    {
        return [
            'roles' => array_map(
                static fn (UserRole $role): array => $role->toGdprArray(),
                $this->roles->getValues(),
            ),
            'settings' => $this->settings?->toGdprArray(),
        ];
    }
}
