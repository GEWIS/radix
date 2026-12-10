<?php

declare(strict_types=1);

namespace App\Entity\User;

use App\Entity\Application\Traits\IdentifiableTrait;
use App\Entity\Association\Body;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\JoinColumn;
use Doctrine\ORM\Mapping\ManyToOne;
use Doctrine\ORM\Mapping\Table;
use Doctrine\ORM\Mapping\UniqueConstraint;

/**
 * A body ROLE_ADMIN has allowed to manage association-wide groups: groups that are linked to no
 * body, the replacement for the directories' groups. One row per allowed body, so the row's
 * existence is the allowance; its chair and secretary manage those groups for as long as the row
 * stands ({@see \App\Security\User\ScimGroupVoter}).
 */
#[Entity]
#[Table(name: 'GroupPermission')]
#[UniqueConstraint(
    name: 'group_permission_body_uniq',
    columns: [
        'body_id',
    ],
)]
class GroupPermission
{
    use IdentifiableTrait;

    #[ManyToOne(
        targetEntity: Body::class,
    )]
    #[JoinColumn(
        name: 'body_id',
        referencedColumnName: 'id',
        nullable: false,
        onDelete: 'CASCADE',
    )]
    public Body $body;

    public function __construct(Body $body)
    {
        $this->body = $body;
    }
}
