<?php

declare(strict_types=1);

namespace App\Service\Scim;

use App\Entity\User\Group;
use App\Repository\Association\MemberRepository;
use App\Repository\User\GroupRepository;

use function array_keys;
use function array_shift;

/**
 * Resolves the active member lidnrs a group pushes. A derived group takes its membership from the
 * resolver; a custom group pushes the union of its stored members and the members of every group
 * it contains, restricted to the active members in the register. The administration's
 * effective member count uses the same method, so the count and the push cannot disagree.
 */
final readonly class ScimGroupMembership
{
    public function __construct(
        private ScimGroupResolver $groupResolver,
        private GroupRepository $groupRepository,
        private MemberRepository $memberRepository,
    ) {
    }

    /**
     * @return list<int>
     */
    public function memberLidnrs(
        Group $group,
        ?ResolvedScimGroup $resolved = null,
    ): array {
        if ($group->derived) {
            if (null !== $resolved) {
                return $resolved->memberLidnrs;
            }

            if (null === $group->sourceKey) {
                return [];
            }

            $group = $this->groupResolver->resolve($group->sourceKey);

            return null === $group
                ? []
                : $group->memberLidnrs;
        }

        return $this->customGroupMemberLidnrs($group);
    }

    /**
     * @return list<int>
     */
    private function customGroupMemberLidnrs(Group $group): array
    {
        $seen = [];
        $queue = [$group];
        $lidnrs = [];
        while ([] !== $queue) {
            $current = array_shift($queue);
            $currentId = $current->id;
            if (
                null === $currentId
                || isset($seen[$currentId])
            ) {
                continue;
            }

            $seen[$currentId] = true;

            if ($current->derived) {
                if (null !== $current->sourceKey) {
                    $resolved = $this->groupResolver->resolve((string) $current->sourceKey);
                    if (null !== $resolved) {
                        foreach ($resolved->memberLidnrs as $lidnr) {
                            $lidnrs[$lidnr] = true;
                        }
                    }
                }

                continue;
            }

            foreach ($this->groupRepository->findMemberLidnrs($current) as $lidnr) {
                $lidnrs[$lidnr] = true;
            }

            foreach ($current->getMemberships() as $membership) {
                if (null === $membership->childGroup) {
                    continue;
                }

                $queue[] = $membership->childGroup;
            }
        }

        return $this->memberRepository->findActiveLidnrs(
            array_keys($lidnrs),
        );
    }
}
