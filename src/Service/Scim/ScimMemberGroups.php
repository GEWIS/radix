<?php

declare(strict_types=1);

namespace App\Service\Scim;

use App\Repository\User\GroupRepository;

use function array_unique;
use function array_values;
use function in_array;
use function str_starts_with;

/**
 * The group source keys a member event has to resync: every derived group the member may belong
 * to, the custom groups their stored membership names and the custom groups that compose those,
 * at any depth. A group whose membership is derived from the member's state is included even
 * when the member is currently inactive, because that is how a hidden, expired, deleted or
 * retyped member is removed from it.
 */
final readonly class ScimMemberGroups
{
    public function __construct(
        private ScimGroupResolver $groupResolver,
        private GroupRepository $groupRepository,
    ) {
    }

    /**
     * Every group that could have contained the member before or after a state change.
     *
     * @return list<string>
     */
    public function refsForMember(int $lidnr): array
    {
        $keys = $this->groupResolver->refsForMember($lidnr);
        foreach ($this->groupRepository->findCustomGroupsForMember($lidnr) as $custom) {
            if (null !== $custom['sourceKey']) {
                $keys[] = (string) $custom['sourceKey'];
            }

            foreach ($this->groupRepository->findAncestorSourceKeys((int) $custom['id']) as $parentKey) {
                $keys[] = $parentKey;
            }
        }

        return array_values(
            array_unique($keys),
        );
    }

    /**
     * The derived groups whose current membership actually contains the member, so a new SCIM
     * id resyncs only the groups the member belongs to, plus the custom groups that compose them.
     *
     * @return list<string>
     */
    public function currentRefsForMember(int $lidnr): array
    {
        $keys = $this->refsForMember($lidnr);
        $current = [];
        foreach ($keys as $sourceKey) {
            if (
                str_starts_with(
                    $sourceKey,
                    ScimGroupKey::CUSTOM_SOURCE_KEY_PREFIX,
                )
            ) {
                $current[] = $sourceKey;

                continue;
            }

            $resolved = $this->groupResolver->resolve($sourceKey);
            if (
                null === $resolved
                || !in_array(
                    $lidnr,
                    $resolved->memberLidnrs,
                    true,
                )
            ) {
                continue;
            }

            $current[] = $sourceKey;
        }

        return array_values(array_unique($current));
    }
}
