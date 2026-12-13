<?php

declare(strict_types=1);

namespace App\Entity\Association\SubDecision\Member;

use App\Doctrine\Query\Queryable;
use App\Entity\Association\Member;
use App\Entity\Association\SubDecision;
use App\Entity\Association\Traits\MemberAwareTrait;
use App\Repository\Association\SubDecision\Member\WarningRepository;
use Doctrine\ORM\Mapping\Entity;

use function assert;

/**
 * An official warning issued to a member by the board.
 */
#[Entity(repositoryClass: WarningRepository::class)]
#[Queryable]
class Warning extends SubDecision
{
    use MemberAwareTrait;

    /**
     * Get the member who is warned.
     */
    public function getMember(): Member
    {
        // The trait keeps the association nullable for mapping reasons; a warning always names the member it is
        // issued to.
        assert(null !== $this->member);

        return $this->member;
    }
}
