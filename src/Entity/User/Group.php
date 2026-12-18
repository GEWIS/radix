<?php

declare(strict_types=1);

namespace App\Entity\User;

use App\Entity\Application\Traits\IdentifiableTrait;
use App\Entity\Association\Body;
use App\Entity\Association\Member;
use App\Entity\Register\Enums\InstallationFunctions;
use App\Entity\User\Enums\ScimGroupStatus;
use App\Repository\User\GroupRepository;
use DateTimeImmutable;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\JoinColumn;
use Doctrine\ORM\Mapping\ManyToOne;
use Doctrine\ORM\Mapping\OneToMany;
use Doctrine\ORM\Mapping\Table;
use Doctrine\ORM\Mapping\UniqueConstraint;

/**
 * A group the SCIM sync pushes to the source: one row per group, carrying the source's group
 * identifier and the last successful push.
 *
 * A derived group takes its membership from the register at push time: the row's fields record
 * which projection fact the membership comes from (a body's membership, one body function, one
 * association year's board, a fixed board group, or a status), and nothing about the membership
 * is stored or editable. A custom group stores its membership rows, its members and the groups
 * it contains and is managed by the body's keyholders, or, when it is linked to no body, by the
 * keyholders of a body the administration allowed it (ROLE_GROUP_ADMIN).
 */
#[Entity(repositoryClass: GroupRepository::class)]
#[Table(name: '"Group"')]
#[UniqueConstraint(
    name: 'group_source_key_uniq',
    columns: [
        'sourceKey',
    ],
)]
class Group
{
    use IdentifiableTrait;

    /**
     * The name the group is pushed under, and what the source correlates groups by. A derived
     * group keeps the name the resolver derived when it was last pushed; a custom group keeps
     * the body's prefix and the name its keyholders set.
     */
    #[Column(type: Types::STRING)]
    public string $displayName;

    /**
     * Whether the membership is derived from the register or stored on the group. Derived groups
     * are read-only in the administration; custom groups are editable by the body's keyholders.
     */
    #[Column(
        type: Types::BOOLEAN,
        options: ['default' => true],
    )]
    public bool $derived;

    /**
     * The body the group belongs to: a body's membership group, a body function group, or a
     * custom group. Null for the association-wide groups (boards and statuses).
     */
    #[ManyToOne(
        targetEntity: Body::class,
    )]
    #[JoinColumn(
        name: 'body_id',
        referencedColumnName: 'id',
        nullable: true,
        onDelete: 'CASCADE',
    )]
    public ?Body $body = null;

    /**
     * Whether this row is a fraternity's inactive-members group rather than the body's active
     * membership group. Only meaningful with {@see $body}; the inactive-members group is a row
     * of its own.
     */
    #[Column(
        type: Types::BOOLEAN,
        options: ['default' => false],
    )]
    public bool $inactiveMembersGroup = false;

    /**
     * The officeholder function of a body function group. Only meaningful with {@see $body}.
     */
    #[Column(
        type: Types::STRING,
        enumType: InstallationFunctions::class,
        nullable: true,
    )]
    public ?InstallationFunctions $bodyFunction = null;

    /**
     * The first calendar year of the association year of a board group (BOARD_44 is the board of
     * 2025-26, so its year is 2025). {@see \App\Entity\Association\AssociationYear} is a value
     * object rather than an entity, so the year is carried as a number rather than a reference.
     */
    #[Column(
        type: Types::INTEGER,
        nullable: true,
    )]
    public ?int $boardYear = null;

    /**
     * The fixed board group marker: `current`, `recent`, or a board function group
     * (`function:<name>`, with a `:plus` suffix for the released-but-undischarged group).
     */
    #[Column(
        type: Types::STRING,
        nullable: true,
    )]
    public ?string $boardMarker = null;

    /**
     * The status group: one membership type, or one of the fixed groups.
     */
    #[Column(
        type: Types::STRING,
        enumType: ScimGroupStatus::class,
        nullable: true,
    )]
    public ?ScimGroupStatus $status = null;

    /**
     * The identifier the SCIM source gave the group, null until the first successful push.
     */
    #[Column(
        type: Types::STRING,
        nullable: true,
    )]
    public ?string $scimId = null;

    /**
     * The last successful SCIM push of this group. Only the SCIM sync writes it, and only
     * sensible when a push just succeeded.
     */
    #[Column(
        type: Types::DATETIME_IMMUTABLE,
        nullable: true,
    )]
    public ?DateTimeImmutable $scimSyncedAt = null;

    /**
     * The stable identity the sync addresses the group by. A derived group's key is a body's
     * foundation hash, a board key or a status key; a custom group carries its own `GROUP:<id>`
     * key once it has an id. Unique, and the lookup a sync message resolves the row through.
     */
    #[Column(
        type: Types::STRING,
        length: 255,
        nullable: true,
    )]
    public ?string $sourceKey = null;

    /**
     * The stored membership of a custom group. A derived group has none: its membership is
     * derived from the register at push time.
     *
     * @var Collection<array-key, GroupMembership>
     */
    #[OneToMany(
        targetEntity: GroupMembership::class,
        mappedBy: 'group',
        cascade: [
            'persist',
            'remove',
        ],
        orphanRemoval: true,
    )]
    private Collection $memberships;

    public function __construct(
        string $displayName,
        bool $derived = true,
        ?Body $body = null,
    ) {
        $this->displayName = $displayName;
        $this->derived = $derived;
        $this->body = $body;
        $this->memberships = new ArrayCollection();
    }

    /**
     * @return Collection<array-key, GroupMembership>
     */
    public function getMemberships(): Collection
    {
        return $this->memberships;
    }

    public function addMember(Member $member): void
    {
        if ($this->isMember($member->lidnr)) {
            return;
        }

        $this->memberships->add(new GroupMembership($this, $member));
    }

    public function removeMember(Member $member): void
    {
        foreach ($this->memberships as $membership) {
            if ($membership->member?->lidnr !== $member->lidnr) {
                continue;
            }

            $this->memberships->removeElement($membership);

            return;
        }
    }

    public function isMember(int $lidnr): bool
    {
        foreach ($this->memberships as $membership) {
            if ($membership->member?->lidnr === $lidnr) {
                return true;
            }
        }

        return false;
    }

    public function addNestedGroup(Group $childGroup): void
    {
        if ($this->hasNestedGroup($childGroup)) {
            return;
        }

        $this->memberships->add(GroupMembership::nested($this, $childGroup));
    }

    public function removeNestedGroup(Group $childGroup): void
    {
        foreach ($this->memberships as $membership) {
            if ($membership->childGroup?->id !== $childGroup->id) {
                continue;
            }

            $this->memberships->removeElement($membership);

            return;
        }
    }

    public function hasNestedGroup(Group $childGroup): bool
    {
        foreach ($this->memberships as $membership) {
            if ($membership->childGroup?->id === $childGroup->id) {
                return true;
            }
        }

        return false;
    }
}
