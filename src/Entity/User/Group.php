<?php

declare(strict_types=1);

namespace App\Entity\User;

use App\Entity\Application\Traits\IdentifiableTrait;
use App\Entity\Association\Body;
use App\Entity\Association\Member;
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
 * A derived group takes its membership from the register at push time: its source key names
 * the projection fact it represents, and its body relation links body groups to their body.
 * Nothing about the membership is stored or editable. A custom group stores its membership
 * rows and its members; association-wide groups may also contain other groups. Body groups are
 * managed by the body's chair and secretary, association-wide groups by the chair and secretary
 * of a body the administration allowed it (ROLE_GROUP_ADMIN).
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
     * the body's prefix and the name its chair and secretary set.
     */
    #[Column(type: Types::STRING)]
    public string $displayName;

    /**
     * Whether the membership is derived from the register or stored on the group. Derived groups
     * are read-only in the administration; custom groups are editable by the body's chair and
     * secretary.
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
     * A hash of the last payload pushed for this group, so an unchanged group is not pushed
     * again between full repair runs.
     */
    #[Column(
        type: Types::STRING,
        length: 64,
        nullable: true,
    )]
    public ?string $scimHash = null;

    /**
     * A hash of the group's name and external identifier, so a push whose membership alone
     * changed can send a membership delta instead of the whole group.
     */
    #[Column(
        type: Types::STRING,
        length: 64,
        nullable: true,
    )]
    public ?string $scimMetadataHash = null;

    /**
     * The remote member ids of the last successful push, for computing the next delta.
     *
     * @var list<string>|null
     */
    #[Column(
        type: Types::JSON,
        nullable: true,
    )]
    public ?array $scimMembers = null;

    /**
     * The stable identity the sync addresses the group by. A derived group's key is a body's
     * foundation hash, a board key or a status key; a custom group uses its own `GROUP:<id>`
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
