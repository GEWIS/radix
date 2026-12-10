<?php

declare(strict_types=1);

namespace App\Service\Scim;

use App\Entity\Association\Member;

/**
 * The local facts a SCIM user is built from. A plain data object on purpose: the register's
 * member entity stays out of the mapper, which keeps it a pure function.
 */
final readonly class UserScimSource
{
    public function __construct(
        public string $lidnr,
        public string $firstName,
        public string $lastName,
        public ?string $email = null,
        public bool $active = true,
    ) {
    }

    /**
     * The projection's member as a SCIM user. A lapsed membership, including a graduate's, is
     * inactive, and hidden is the register's own lock and makes the account inactive as well.
     * Deleted members are removed by the coordinator rather than mapped.
     */
    public static function fromMember(Member $member): self
    {
        return new self(
            lidnr: (string) $member->lidnr,
            firstName: $member->firstName,
            lastName: $member->lastName,
            email: $member->email,
            active: !$member->deleted
                && !$member->hidden
                && !$member->isExpired(),
        );
    }
}
