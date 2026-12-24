<?php

declare(strict_types=1);

namespace App\Service\Scim;

use function array_fill_keys;
use function array_intersect_key;

/**
 * A per-sweep map of member number to SCIM id. Loading it once avoids querying and binding
 * thousands of ids for every status or body group in the same sweep. The cache lives only for
 * one sweep and is not shared between requests or workers.
 */
final class ScimMemberIdCache
{
    /**
     * @param array<int, string> $ids lidnr to SCIM id
     */
    public function __construct(
        private array $ids,
    ) {
    }

    /**
     * @param list<int> $lidnrs
     *
     * @return array<int, string>
     */
    public function idsFor(array $lidnrs): array
    {
        if ([] === $lidnrs) {
            return [];
        }

        return array_intersect_key(
            $this->ids,
            array_fill_keys(
                $lidnrs,
                true,
            ),
        );
    }

    /**
     * @param array<int, string> $ids
     */
    public function add(array $ids): void
    {
        foreach ($ids as $lidnr => $scimId) {
            $this->ids[$lidnr] = $scimId;
        }
    }
}
