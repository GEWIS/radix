<?php

declare(strict_types=1);

namespace App\Entity\Association;

use App\Doctrine\Query\Queryable;
use App\Entity\Association\MailingList as MailingListModel;
use App\Repository\Association\MailingListMemberRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\Id;
use Doctrine\ORM\Mapping\JoinColumn;
use Doctrine\ORM\Mapping\ManyToOne;

/**
 * Mailing List Member model (partial)
 *
 * This class is a connector for the many-to-many association between {@see MailingList}s and {@see Member}s, so it
 * can carry additional properties.
 *
 * A subscription is identified by the list and the address that is subscribed to it, as that is the pair the register
 * records a change for; the member is stored alongside it but is not part of the identifier.
 *
 * A subscription the register has only marked for removal is not projected, so everything here is a subscription that
 * actually stands.
 *
 * @phpstan-import-type MailingListGdprArrayType from MailingListModel as ImportedMailingListGdprArrayType
 * @phpstan-type MailingListMemberGdprArrayType = array{
 *     list: ImportedMailingListGdprArrayType,
 *     email: string,
 * }
 */
#[Entity(repositoryClass: MailingListMemberRepository::class)]
#[Queryable]
class MailingListMember
{
    /**
     * Mailing list.
     */
    #[Id]
    #[ManyToOne(
        targetEntity: MailingList::class,
        inversedBy: 'mailingListMemberships',
    )]
    #[JoinColumn(
        name: 'mailingList',
        referencedColumnName: 'name',
    )]
    public MailingList $mailingList;

    /**
     * Member. A subscription has no owner once the member is gone, and unsubscribing them is already the first thing
     * that happens when a member is removed; the cascade only guarantees that a subscription the projection still
     * contains cannot stop the member from being removed.
     */
    #[ManyToOne(
        targetEntity: Member::class,
        inversedBy: 'mailingListMemberships',
    )]
    #[JoinColumn(
        name: 'member',
        referencedColumnName: 'lidnr',
        nullable: false,
        onDelete: 'CASCADE',
    )]
    public Member $member;

    /**
     * Email address on the list
     */
    #[Id]
    #[Column(type: Types::STRING)]
    public string $email;

    public function __construct()
    {
    }

    /**
     * @return MailingListMemberGdprArrayType
     */
    public function toGdprArray(): array
    {
        return [
            'list' => $this->mailingList->toGdprArray(),
            'email' => $this->email,
        ];
    }
}
