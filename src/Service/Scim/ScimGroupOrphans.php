<?php

declare(strict_types=1);

namespace App\Service\Scim;

use App\Repository\User\GroupRepository;

/**
 * Finds the remote group objects the sync owns by identifier but no local group produces.
 */
final readonly class ScimGroupOrphans
{
    public function __construct(
        private ScimGroupResolver $groupResolver,
        private GroupRepository $groupRepository,
    ) {
    }

    /**
     * @param iterable<ScimGroup> $remoteGroups
     *
     * @return list<ScimGroup>
     */
    public function find(iterable $remoteGroups): array
    {
        $localExternalIds = [];
        foreach ($this->groupResolver->allSourceKeys() as $sourceKey) {
            $resolved = $this->groupResolver->resolve($sourceKey);
            if (null === $resolved) {
                continue;
            }

            $localExternalIds[$resolved->externalId] = true;
        }

        foreach ($this->groupRepository->findAll() as $group) {
            if (
                null === $group->id
                || $group->derived
            ) {
                continue;
            }

            $localExternalIds[ScimGroupKey::customExternalId((int) $group->id)] = true;
        }

        $orphans = [];
        foreach ($remoteGroups as $group) {
            if (
                null === $group->remoteId
                || null === $group->externalId
                || !ScimGroupKey::isOurs($group->externalId)
                || isset($localExternalIds[$group->externalId])
            ) {
                continue;
            }

            $orphans[] = $group;
        }

        return $orphans;
    }
}
