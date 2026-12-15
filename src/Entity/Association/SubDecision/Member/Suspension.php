<?php

declare(strict_types=1);

namespace App\Entity\Association\SubDecision\Member;

use App\Doctrine\Query\Queryable;
use App\Entity\Association\Member;
use App\Entity\Association\SubDecision;
use App\Entity\Association\Traits\MemberAwareTrait;
use App\Repository\Association\SubDecision\Member\SuspensionRepository;
use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Entity;

use function assert;

/**
 * The suspension of a member, for a period that both ends are part of.
 */
#[Entity(repositoryClass: SuspensionRepository::class)]
#[Queryable]
class Suspension extends SubDecision
{
    use MemberAwareTrait;

    /**
     * The first day of the suspension.
     *
     * Named `since` rather than `from`, which is a reserved word in both of the databases this table exists in and
     * would have to be quoted everywhere it is read.
     */
    #[Column(type: Types::DATE_IMMUTABLE)]
    public DateTimeImmutable $since;

    /**
     * The last day of the suspension, which is part of it.
     */
    #[Column(type: Types::DATE_IMMUTABLE)]
    public DateTimeImmutable $until;

    /**
     * Get the member who is suspended.
     */
    public function getMember(): Member
    {
        // The trait keeps the association nullable for mapping reasons; a suspension always names the member it is
        // imposed on.
        assert(null !== $this->member);

        return $this->member;
    }
}
