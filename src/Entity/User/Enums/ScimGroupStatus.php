<?php

declare(strict_types=1);

namespace App\Entity\User\Enums;

use App\Entity\Register\Enums\MembershipTypes;

/**
 * The status group a {@see \App\Entity\User\Group} derives its membership from.
 *
 * A status group is either one membership type on its own, or one of the fixed groups: everyone
 * with a membership or graduate status, the formal classes together, the graduates together, and
 * the keyholders. The membership types are the register's, so the value of a type case is exactly
 * the value of the type it names. Graduate status has no per-type case: GRADUATES is the one
 * group for it.
 */
enum ScimGroupStatus: string
{
    case Everyone = 'everyone';
    case Members = 'members';
    case Graduates = 'graduates';
    case Keyholders = 'keyholders';
    case Ordinary = 'ordinary';
    case External = 'external';
    case Honorary = 'honorary';

    /**
     * The membership type this status names, or null for the fixed groups.
     */
    public function membershipType(): ?MembershipTypes
    {
        return match ($this) {
            self::Ordinary => MembershipTypes::Ordinary,
            self::External => MembershipTypes::External,
            self::Honorary => MembershipTypes::Honorary,
            default => null,
        };
    }
}
