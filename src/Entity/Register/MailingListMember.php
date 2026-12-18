<?php

declare(strict_types=1);

namespace App\Entity\Register;

use App\Repository\Register\MailingListMemberRepository;
use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\Id;
use Doctrine\ORM\Mapping\JoinColumn;
use Doctrine\ORM\Mapping\ManyToOne;
use Doctrine\ORM\Mapping\UniqueConstraint;
use LogicException;

/**
 * Mailing List Member model.
 *
 * Connector for the many-to-many association between {@see MailingList}s and {@see Member}s, carrying the
 * additional properties the synchronization needs.
 *
 * Associations are never propagated to the external list services directly: the database must always show the
 * state of a member's mailing list subscriptions, so persisting this entity takes priority and synchronization
 * runs through cron jobs driven by the properties below.
 */
#[Entity(repositoryClass: MailingListMemberRepository::class)]
#[UniqueConstraint(
    name: 'mailinglistmember_unique_idx',
    columns: [
        'mailingList',
        'member',
        'email',
    ],
)]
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
     * Member.
     */
    #[ManyToOne(
        targetEntity: Member::class,
        inversedBy: 'mailingListMemberships',
    )]
    #[JoinColumn(
        name: 'member',
        referencedColumnName: 'lidnr',
        nullable: true,
    )]
    public private(set) ?Member $member = null;

    /**
     * The email address this entry applies to, so an address change is recorded as two entries: toBeDeleted for
     * the old address, toBeCreated for the new one.
     */
    #[Id]
    #[Column(
        type: Types::STRING,
        nullable: false,
    )]
    public string $email;

    /**
     * When this association was last synced to/from the external list service.
     */
    #[Column(
        type: Types::DATETIME_IMMUTABLE,
        nullable: true,
    )]
    public private(set) ?DateTimeImmutable $lastSyncOn = null;

    /**
     * Whether the last attempted sync was successful.
     *
     * At creation of the association, no sync has taken place (i.e. {@see MailingListMember::$lastSyncOn} is `null`) so
     * we default to `false`.
     */
    #[Column(type: Types::BOOLEAN)]
    public bool $lastSyncSuccess = false;

    /**
     * Whether this entry still needs to be created on the external list service.
     */
    #[Column(type: Types::BOOLEAN)]
    public bool $toBeCreated = true;

    /**
     * Whether this entry still needs to be removed from the external list service.
     *
     * It indicates that there is no longer an association between the mailing list and the member.
     */
    #[Column(type: Types::BOOLEAN)]
    public bool $toBeDeleted = false;

    public function __construct()
    {
    }

    /**
     * Set the member.
     * By default, this also sets the email address, but can be overridden with setEmail().
     */
    public function setMember(Member $member): void
    {
        $this->member = $member;
        // A membership is entered against an address, so a member without one has nothing to be entered on a list
        // with. Assigning it was already a type error; throwing here reports what went wrong.
        $this->email = $member->email ?? throw new LogicException('member without an e-mail address');
    }

    /**
     * Unset the member.
     * This is used to remove the reference to a member when the mailing list membership has to be deleted.
     */
    public function unsetMember(): void
    {
        if (!$this->toBeDeleted) {
            throw new LogicException(
                'MailingListMember member can only be unset when the mailing list membership is marked to be deleted.',
            );
        }

        $this->member = null;
    }

    /**
     * Set when the last sync happened.
     */
    public function setLastSyncOn(DateTimeImmutable $lastSyncOn = new DateTimeImmutable()): void
    {
        $this->lastSyncOn = $lastSyncOn;
    }
}
