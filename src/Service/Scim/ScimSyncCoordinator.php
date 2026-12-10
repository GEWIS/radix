<?php

declare(strict_types=1);

namespace App\Service\Scim;

use App\Entity\Association\Member;
use App\Entity\User\Group;
use App\Exception\Scim\ScimException;
use App\Exception\Scim\ScimNotFoundException;
use App\Repository\Association\MemberRepository;
use App\Repository\User\GroupRepository;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

use function array_diff;
use function array_keys;
use function array_unique;
use function array_values;
use function hash;
use function is_array;
use function json_encode;

use const JSON_THROW_ON_ERROR;

/**
 * The single place that pushes users and groups to the SCIM source, including the dependency
 * between them: a group cannot name a member before that member's SCIM id exists, so syncing a
 * group first creates the missing accounts. A sweep creates every missing account of a live
 * member before it pushes each group once, instead of deferring groups per missing member. A
 * derived group whose source key no longer resolves is deleted with its remote object.
 */
final class ScimSyncCoordinator
{
    public function __construct(
        private readonly ScimClientInterface $client,
        private readonly UserScimMapper $userMapper,
        private readonly GroupScimMapper $groupMapper,
        private readonly ScimGroupResolver $groupResolver,
        private readonly ScimGroupCatalog $catalog,
        private readonly ScimGroupMembership $groupMembership,
        private readonly ScimMemberGroups $memberGroups,
        private readonly GroupRepository $groupRepository,
        private readonly MemberRepository $memberRepository,
        #[Autowire(service: 'doctrine.orm.application_entity_manager')]
        private readonly EntityManagerInterface $entityManager,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Push one account. Group keys are resynced after the push when the caller named them (a
     * member state change whose old and new groups are known) or when the SCIM id was newly
     * assigned, in which case only the groups the member actually belongs to are resynced.
     *
     * @param list<string>|null $resyncGroupKeys
     */
    public function syncUser(
        int $lidnr,
        ?array $resyncGroupKeys = null,
        bool $fullRepair = false,
    ): void {
        $seen = [];
        $this->syncUserInternal(
            $lidnr,
            $resyncGroupKeys,
            true,
            $fullRepair,
            $seen,
        );
    }

    /**
     * Push one group. A derived group that no longer resolves is deleted; a derived group that
     * changes membership resyncs every custom group that contains it, including ancestors.
     */
    public function syncGroup(
        string $sourceKey,
        bool $fullRepair = false,
    ): void {
        $seen = [];
        $this->syncGroupInternal(
            $sourceKey,
            $fullRepair,
            $seen,
        );
    }

    /**
     * Push every account first, then every derived and custom group once. A full repair ignores
     * the content hashes, because only a full push detects changes made in Authentik.
     */
    public function sweep(bool $fullRepair = false): void
    {
        $seen = [];
        $this->sweepUsersInternal(
            $fullRepair,
            $seen,
        );
        $this->sweepGroupsInternal(
            $fullRepair,
            $seen,
        );
    }

    public function sweepUsers(bool $fullRepair = false): void
    {
        $seen = [];
        $this->sweepUsersInternal(
            $fullRepair,
            $seen,
        );
    }

    public function sweepGroups(bool $fullRepair = false): void
    {
        $seen = [];
        $this->sweepGroupsInternal(
            $fullRepair,
            $seen,
        );
    }

    /**
     * @param array<string, true> $seen
     */
    private function sweepUsersInternal(
        bool $fullRepair,
        array &$seen,
    ): void {
        foreach ($this->memberRepository->findAll() as $member) {
            $this->syncUserInternal(
                $member->lidnr,
                null,
                false,
                $fullRepair,
                $seen,
            );
        }
    }

    /**
     * @param array<string, true> $seen
     */
    private function sweepGroupsInternal(
        bool $fullRepair,
        array &$seen,
    ): void {
        foreach ($this->groupResolver->allSourceKeys() as $sourceKey) {
            $this->syncGroupInternal(
                $sourceKey,
                $fullRepair,
                $seen,
            );
        }

        foreach ($this->groupRepository->findDerivedSourceKeys() as $sourceKey) {
            $this->syncGroupInternal(
                $sourceKey,
                $fullRepair,
                $seen,
            );
        }

        foreach ($this->groupRepository->findCustomSourceKeys() as $sourceKey) {
            $this->syncGroupInternal(
                $sourceKey,
                $fullRepair,
                $seen,
            );
        }
    }

    /**
     * Delete an account whose member was removed from the register.
     */
    public function deleteUser(
        int $lidnr,
        string $remoteId,
    ): void {
        $this->client->deleteUser($remoteId);
        $this->logger->info(
            'SCIM account {lidnr} is deleted after the member was removed.',
            ['lidnr' => $lidnr],
        );
    }

    public function deleteRemoteGroup(string $remoteId): void
    {
        $this->client->deleteGroup($remoteId);
    }

    /**
     * @param list<string>|null   $resyncGroupKeys
     * @param array<string, true> $seen
     */
    private function syncUserInternal(
        int $lidnr,
        ?array $resyncGroupKeys,
        bool $resyncGroups,
        bool $fullRepair,
        array &$seen,
    ): void {
        $member = $this->memberRepository->find($lidnr);
        if (null === $member) {
            $this->logger->debug(
                'SCIM sync skips member {lidnr}; they are no longer in the register.',
                ['lidnr' => $lidnr],
            );

            return;
        }

        if ($member->deleted) {
            $this->deleteDeletedMember($member);
            if ($resyncGroups) {
                $groupKeys = $resyncGroupKeys ?? $this->memberGroups->refsForMember($lidnr);
                foreach (array_values(array_unique($groupKeys)) as $sourceKey) {
                    $this->syncGroupInternal(
                        $sourceKey,
                        $fullRepair,
                        $seen,
                    );
                }
            }

            return;
        }

        $scimUser = $this->userMapper->map(UserScimSource::fromMember($member));
        $hash = $this->hash($scimUser->toArray());
        $previousScimId = $member->scimId;
        $pushed = false;

        if (
            $fullRepair
            || null === $member->scimId
            || $member->scimHash !== $hash
        ) {
            $remoteId = $this->pushUser(
                $member,
                $scimUser,
            );
            if (null === $remoteId) {
                $this->logger->error(
                    'The SCIM source returned success without a remote id for member {lidnr}.',
                    ['lidnr' => $lidnr],
                );

                return;
            }

            $member->scimId = $remoteId;
            $member->scimHash = $hash;
            $member->scimSyncedAt = new DateTimeImmutable();
            $this->entityManager->flush();
            $pushed = true;

            $this->logger->info(
                'SCIM user {lidnr} is in sync with remote id {remoteId}.',
                [
                    'lidnr' => $lidnr,
                    'remoteId' => $remoteId,
                ],
            );
        }

        if (!$resyncGroups) {
            return;
        }

        $groupKeys = $resyncGroupKeys ?? [];
        if (
            $pushed
            && (
                null === $previousScimId
                || $previousScimId !== $member->scimId
            )
        ) {
            $groupKeys = [
                ...$groupKeys,
                ...$this->memberGroups->currentRefsForMember($lidnr),
            ];
        }

        foreach (array_values(array_unique($groupKeys)) as $sourceKey) {
            $this->syncGroupInternal(
                $sourceKey,
                $fullRepair,
                $seen,
            );
        }
    }

    /**
     * Remove the remote account of a member the register deleted, and clear the local SCIM
     * identifiers so a deleted member is never pushed again.
     */
    private function deleteDeletedMember(Member $member): void
    {
        if (null !== $member->scimId) {
            try {
                $this->client->deleteUser($member->scimId);
            } catch (ScimException $exception) {
                $this->logger->warning(
                    'SCIM user delete failed for member {lidnr} (remote id {remoteId}): {reason}',
                    [
                        'lidnr' => $member->lidnr,
                        'remoteId' => $member->scimId,
                        'reason' => $exception->getMessage(),
                    ],
                );

                throw $exception;
            }

            $this->logger->info(
                'SCIM account {lidnr} is deleted after the member was deleted.',
                ['lidnr' => $member->lidnr],
            );
        }

        if (
            null === $member->scimId
            && null === $member->scimHash
            && null === $member->scimSyncedAt
        ) {
            return;
        }

        $member->scimId = null;
        $member->scimHash = null;
        $member->scimSyncedAt = null;
        $this->entityManager->flush();
    }

    private function pushUser(
        Member $member,
        ScimUser $scimUser,
    ): ?string {
        try {
            if (null !== $member->scimId) {
                try {
                    return $this->client->updateUser(
                        $member->scimId,
                        $scimUser,
                    )->remoteId;
                } catch (ScimNotFoundException) {
                    $member->scimId = null;
                    $member->scimHash = null;
                    $this->entityManager->flush();
                }
            }

            return $this->client->createUser($scimUser)->remoteId;
        } catch (ScimException $exception) {
            $this->logger->warning(
                'SCIM user sync failed for member {lidnr} (remote id {remoteId}): {reason}',
                [
                    'lidnr' => $member->lidnr,
                    'remoteId' => $member->scimId,
                    'reason' => $exception->getMessage(),
                ],
            );

            throw $exception;
        }
    }

    /**
     * @param array<string, true> $seen
     */
    private function syncGroupInternal(
        string $sourceKey,
        bool $fullRepair,
        array &$seen,
    ): void {
        if (isset($seen[$sourceKey])) {
            return;
        }

        $seen[$sourceKey] = true;

        $group = $this->groupRepository->findOneBy(
            [
                'sourceKey' => $sourceKey,
            ],
        );
        $resolved = null;
        if (null === $group) {
            $resolved = $this->groupResolver->resolve($sourceKey);
            if (null === $resolved) {
                $this->logger->debug(
                    'SCIM group sync skipped; source key {sourceKey} resolves to no group.',
                    ['sourceKey' => $sourceKey],
                );

                return;
            }

            $group = $this->catalog->groupFor(
                $sourceKey,
                $resolved->displayName,
            );
            if (null === $group) {
                $this->logger->debug(
                    'SCIM group sync skipped; source key {sourceKey} names no local group.',
                    ['sourceKey' => $sourceKey],
                );

                return;
            }

            $this->entityManager->persist($group);
            $this->entityManager->flush();
        }

        if ($group->derived) {
            $resolved ??= $this->groupResolver->resolve($sourceKey);
            if (null === $resolved) {
                $this->deleteStaleDerivedGroup(
                    $group,
                    $fullRepair,
                    $seen,
                );

                return;
            }

            $group->displayName = $resolved->displayName;
            $displayName = $resolved->displayName;
            $externalId = $resolved->externalId;
        } else {
            $displayName = $group->displayName;
            $externalId = ScimGroupKey::customExternalId(
                (int) $group->id,
            );
        }

        $memberLidnrs = $this->groupMembership->memberLidnrs(
            $group,
            $resolved,
        );
        $remoteIds = $this->memberRepository->findScimIds($memberLidnrs);
        $missing = array_values(array_diff(
            $memberLidnrs,
            array_keys($remoteIds),
        ));
        if ([] !== $missing) {
            foreach ($missing as $lidnr) {
                $this->syncUserInternal(
                    $lidnr,
                    null,
                    false,
                    $fullRepair,
                    $seen,
                );
            }

            $remoteIds = $this->memberRepository->findScimIds($memberLidnrs);
            if (
                [] !== array_diff(
                    $memberLidnrs,
                    array_keys($remoteIds),
                )
            ) {
                $this->logger->debug(
                    'SCIM group sync of {sourceKey} is deferred; member accounts are still missing.',
                    ['sourceKey' => $sourceKey],
                );

                return;
            }
        }

        $scimGroup = $this->groupMapper->map(new GroupScimSource(
            displayName: $displayName,
            externalId: $externalId,
            memberRemoteIds: array_values($remoteIds),
        ));
        $newMembers = $scimGroup->memberRemoteIds;
        $hash = $this->hash($scimGroup->toArray());
        $metadataHash = $this->hash([
            $displayName,
            $externalId,
        ]);

        if (
            !$fullRepair
            && null !== $group->scimId
            && $group->scimHash === $hash
        ) {
            return;
        }

        $previousMembers = is_array($group->scimMembers)
            ? $group->scimMembers
            : [];
        $membershipChanged = $previousMembers !== $newMembers;
        $changed = false;

        try {
            if (null !== $group->scimId) {
                if (
                    !$fullRepair
                    && $group->scimMetadataHash === $metadataHash
                    && is_array($group->scimMembers)
                ) {
                    $add = array_values(array_diff(
                        $newMembers,
                        $group->scimMembers,
                    ));
                    $remove = array_values(array_diff(
                        $group->scimMembers,
                        $newMembers,
                    ));
                    if (
                        [] !== $add
                        || [] !== $remove
                    ) {
                        $this->client->patchGroupMembers(
                            $group->scimId,
                            $add,
                            $remove,
                        );
                        $changed = true;
                    }
                } else {
                    $this->client->updateGroup(
                        $group->scimId,
                        $scimGroup,
                    );
                    $changed = true;
                    if ($fullRepair) {
                        $membershipChanged = true;
                    }
                }
            }
        } catch (ScimNotFoundException) {
            $group->scimId = null;
            $group->scimHash = null;
            $group->scimMetadataHash = null;
            $group->scimMembers = null;
            $this->entityManager->flush();
        } catch (ScimException $exception) {
            $this->logger->warning(
                'SCIM group sync failed for {sourceKey} (remote id {remoteId}): {reason}',
                [
                    'sourceKey' => $sourceKey,
                    'remoteId' => $group->scimId,
                    'reason' => $exception->getMessage(),
                ],
            );

            throw $exception;
        }

        if (null === $group->scimId) {
            try {
                $created = $this->client->createGroup($scimGroup);
            } catch (ScimException $exception) {
                $this->logger->warning(
                    'SCIM group create failed for {sourceKey}: {reason}',
                    [
                        'sourceKey' => $sourceKey,
                        'reason' => $exception->getMessage(),
                    ],
                );

                throw $exception;
            }

            if (null === $created->remoteId) {
                $this->logger->error(
                    'The SCIM source returned success without a remote id for {sourceKey}.',
                    ['sourceKey' => $sourceKey],
                );

                return;
            }

            $group->scimId = $created->remoteId;
            $changed = true;
            $membershipChanged = true;
        }

        if (!$changed) {
            return;
        }

        $group->scimHash = $hash;
        $group->scimMetadataHash = $metadataHash;
        $group->scimMembers = $newMembers;
        $group->scimSyncedAt = new DateTimeImmutable();
        $this->entityManager->flush();

        $this->logger->info(
            'SCIM group {sourceKey} is in sync with remote id {remoteId}.',
            [
                'sourceKey' => $sourceKey,
                'remoteId' => $group->scimId,
            ],
        );

        if (
            !$group->derived
            || !$membershipChanged
            || null === $group->id
        ) {
            return;
        }

        foreach ($this->groupRepository->findAncestorSourceKeys((int) $group->id) as $parentKey) {
            $this->syncGroupInternal(
                $parentKey,
                $fullRepair,
                $seen,
            );
        }
    }

    /**
     * Deletes a derived group whose source key no longer resolves and its remote object, then
     * resyncs the containers whose membership may have included it.
     *
     * @param array<string, true> $seen
     */
    private function deleteStaleDerivedGroup(
        Group $group,
        bool $fullRepair,
        array &$seen,
    ): void {
        $sourceKey = (string) $group->sourceKey;
        $remoteId = $group->scimId;
        $ancestorKeys = null !== $group->id
            ? $this->groupRepository->findAncestorSourceKeys($group->id)
            : [];

        if (null !== $remoteId) {
            try {
                $this->client->deleteGroup($remoteId);
            } catch (ScimException $exception) {
                $this->logger->warning(
                    'SCIM group delete failed for {sourceKey} (remote id {remoteId}): {reason}',
                    [
                        'sourceKey' => $sourceKey,
                        'remoteId' => $remoteId,
                        'reason' => $exception->getMessage(),
                    ],
                );

                throw $exception;
            }
        }

        $this->entityManager->remove($group);
        $this->entityManager->flush();
        // A loaded container still references the removed row through its nested membership.
        $this->entityManager->clear();

        $this->logger->info(
            'SCIM group {sourceKey} is deleted because it no longer resolves.',
            [
                'sourceKey' => $sourceKey,
                'remoteId' => $remoteId,
            ],
        );

        foreach ($ancestorKeys as $parentKey) {
            $this->syncGroupInternal(
                $parentKey,
                $fullRepair,
                $seen,
            );
        }
    }

    /**
     * @param array<string, mixed>|list<mixed> $payload
     */
    private function hash(array $payload): string
    {
        return hash(
            'sha256',
            json_encode(
                $payload,
                JSON_THROW_ON_ERROR,
            ),
        );
    }
}
