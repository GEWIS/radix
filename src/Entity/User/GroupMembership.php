<?php

declare(strict_types=1);

namespace App\Entity\User;

use App\Entity\Application\Traits\IdentifiableTrait;
use App\Entity\Association\Member;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\JoinColumn;
use Doctrine\ORM\Mapping\ManyToOne;
use Doctrine\ORM\Mapping\UniqueConstraint;

/**
 * One membership of a custom SCIM group: either one of the register's members or another group.
 * Graduates are members of the projection like any other, so they need no separate kind. A group
 * contained in another is how the association-wide groups are composed: the source contains users
 * only, so the sync pushes the union of the memberships a group contains.
 *
 * The membership is deleted with its group, and with the member when a hard-deleted member is
 * removed from the projection; a containment goes with the group it points at.
 */
#[Entity]
#[UniqueConstraint(
    name: 'group_membership_uniq',
    columns: [
        'group_id',
        'member_lidnr',
    ],
)]
#[UniqueConstraint(
    name: 'group_membership_nested_uniq',
    columns: [
        'group_id',
        'child_group_id',
    ],
)]
class GroupMembership
{
    use IdentifiableTrait;

    #[ManyToOne(
        targetEntity: Group::class,
        inversedBy: 'memberships',
    )]
    #[JoinColumn(
        name: 'group_id',
        referencedColumnName: 'id',
        nullable: false,
        onDelete: 'CASCADE',
    )]
    public Group $group;

    #[ManyToOne(
        targetEntity: Member::class,
    )]
    #[JoinColumn(
        name: 'member_lidnr',
        referencedColumnName: 'lidnr',
        nullable: true,
        onDelete: 'CASCADE',
    )]
    public ?Member $member = null;

    /**
     * The group this membership contains, when the membership names a group rather than a member.
     * Exactly one of {@see $member} and this is set.
     */
    #[ManyToOne(
        targetEntity: Group::class,
    )]
    #[JoinColumn(
        name: 'child_group_id',
        referencedColumnName: 'id',
        nullable: true,
        onDelete: 'CASCADE',
    )]
    public ?Group $childGroup = null;

    public function __construct(
        Group $group,
        ?Member $member = null,
    ) {
        $this->group = $group;
        $this->member = $member;
    }

    /**
     * A membership of a group in another group.
     */
    public static function nested(
        Group $group,
        Group $childGroup,
    ): self {
        $membership = new self(
            $group,
        );
        $membership->childGroup = $childGroup;

        return $membership;
    }
}
