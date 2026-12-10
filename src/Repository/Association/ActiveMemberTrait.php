<?php

declare(strict_types=1);

namespace App\Repository\Association;

use function sprintf;

/**
 * The register's definition of an active member, in one place: the status, board, body and key
 * queries of the SCIM sync all exclude the same members, and a change to what "active" means
 * must reach all of them.
 */
trait ActiveMemberTrait
{
    /**
     * DQL that excludes deleted, hidden and expired members from the given alias. The clock is
     * the database's, so a query needs no bound timestamp.
     */
    private function activeMemberDql(string $alias): string
    {
        return sprintf(
            '%s.deleted = false AND %s.hidden = false AND %s.expiration > CURRENT_TIMESTAMP()',
            $alias,
            $alias,
            $alias,
        );
    }
}
