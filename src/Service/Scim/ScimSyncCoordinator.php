<?php

declare(strict_types=1);

namespace App\Service\Scim;

use App\Entity\Association\Member;
use App\Entity\User\Group;
use App\Exception\Scim\ScimException;
use App\Exception\Scim\ScimNotFoundException;
use App\Repository\Association\MemberRepository;
use App\Repository\User\GroupRepository;
use Closure;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityNotFoundException;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

use function array_chunk;
use function array_diff;
use function array_keys;
use function array_unique;
use function array_values;
use function count;
use function hash;
use function is_array;
use function json_encode;
use function sort;
use function sprintf;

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
    private const int MAX_CONSECUTIVE_FAILURES = 10;
    private const int FLUSH_BATCH_SIZE = 200;
    private const int HTTP_BATCH_SIZE = 25;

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
        private readonly ScimObjectLock $objectLock,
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
     *
     * @param Closure(): void|null $onProgress
     */
    public function sweep(
        bool $fullRepair = false,
        bool $continueOnError = false,
        ?Closure $onProgress = null,
    ): void {
        $seen = [];
        $this->sweepUsersInternal(
            $fullRepair,
            $continueOnError,
            $onProgress,
            $seen,
        );
        $this->sweepGroupsInternal(
            $fullRepair,
            $continueOnError,
            $onProgress,
            $seen,
        );
    }

    /**
     * @param Closure(): void|null $onProgress
     */
    public function sweepUsers(
        bool $fullRepair = false,
        bool $continueOnError = false,
        ?Closure $onProgress = null,
    ): void {
        $seen = [];
        $this->sweepUsersInternal(
            $fullRepair,
            $continueOnError,
            $onProgress,
            $seen,
        );
    }

    /**
     * @param Closure(): void|null $onProgress
     */
    public function sweepGroups(
        bool $fullRepair = false,
        bool $continueOnError = false,
        ?Closure $onProgress = null,
    ): void {
        $seen = [];
        $this->sweepGroupsInternal(
            $fullRepair,
            $continueOnError,
            $onProgress,
            $seen,
        );
    }

    /**
     * @param Closure(): void|null $onProgress
     * @param array<string, true>  $seen
     */
    private function sweepUsersInternal(
        bool $fullRepair,
        bool $continueOnError,
        ?Closure $onProgress,
        array &$seen,
    ): void {
        $consecutiveFailures = 0;
        foreach ($this->memberRepository->findAll() as $member) {
            if (null !== $onProgress) {
                $onProgress();
            }

            try {
                $this->syncUserInternal(
                    $member->lidnr,
                    null,
                    false,
                    $fullRepair,
                    $seen,
                );
                $consecutiveFailures = 0;
            } catch (ScimException $exception) {
                if (!$continueOnError) {
                    throw $exception;
                }

                ++$consecutiveFailures;
                $this->logger->warning(
                    'SCIM sweep skipped member {lidnr} after a failure: {reason}',
                    [
                        'lidnr' => $member->lidnr,
                        'reason' => $exception->getMessage(),
                    ],
                );

                if ($consecutiveFailures >= self::MAX_CONSECUTIVE_FAILURES) {
                    throw new RuntimeException(
                        sprintf(
                            'SCIM sweep stopped after %d consecutive member failures: %s',
                            $consecutiveFailures,
                            $exception->getMessage(),
                        ),
                        0,
                        $exception,
                    );
                }
            }
        }
    }

    /**
     * @param Closure(): void|null                                                                     $onProgress
     * @param array<string, true>                                                                      $seen
     * @param array{byExternalId: array<string, ScimGroup>, byRemoteId: array<string, ScimGroup>}|null $remoteGroups
     */
    private function sweepGroupsInternal(
        bool $fullRepair,
        bool $continueOnError,
        ?Closure $onProgress,
        array &$seen,
        ?array $remoteGroups = null,
        ?ScimMemberIdCache $memberIds = null,
    ): void {
        $consecutiveFailures = 0;
        $batch = 0;
        foreach (
            [
                ...$this->groupResolver->allSourceKeys(),
                ...$this->groupRepository->findDerivedSourceKeys(),
                ...$this->groupRepository->findCustomSourceKeys(),
            ] as $sourceKey
        ) {
            if (null !== $onProgress) {
                $onProgress();
            }

            try {
                $this->syncGroupInternal(
                    $sourceKey,
                    $fullRepair,
                    $seen,
                    $remoteGroups,
                    $memberIds,
                );
                $consecutiveFailures = 0;
            } catch (ScimException $exception) {
                if (!$continueOnError) {
                    throw $exception;
                }

                ++$consecutiveFailures;
                $this->logger->warning(
                    'SCIM sweep skipped group {sourceKey} after a failure: {reason}',
                    [
                        'sourceKey' => $sourceKey,
                        'reason' => $exception->getMessage(),
                    ],
                );

                if ($consecutiveFailures >= self::MAX_CONSECUTIVE_FAILURES) {
                    throw new RuntimeException(
                        sprintf(
                            'SCIM sweep stopped after %d consecutive group failures: %s',
                            $consecutiveFailures,
                            $exception->getMessage(),
                        ),
                        0,
                        $exception,
                    );
                }
            }

            if (null === $remoteGroups) {
                continue;
            }

            ++$batch;
            if (0 !== $batch % self::FLUSH_BATCH_SIZE) {
                continue;
            }

            $this->entityManager->flush();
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
     * Reconcile every local group against a preloaded remote listing. The listing is
     * authoritative: unchanged groups cause no HTTP request or local write, and membership
     * changes are sent as small PATCHes where possible.
     *
     * @param iterable<ScimGroup>  $remoteGroups
     * @param Closure(): void|null $onProgress
     */
    public function reconcileGroups(
        iterable $remoteGroups,
        bool $continueOnError = true,
        ?Closure $onProgress = null,
    ): void {
        $byExternalId = [];
        $byRemoteId = [];
        foreach ($remoteGroups as $remoteGroup) {
            if (null !== $remoteGroup->externalId) {
                $byExternalId[$remoteGroup->externalId] = $remoteGroup;
            }

            if (null === $remoteGroup->remoteId) {
                continue;
            }

            $byRemoteId[$remoteGroup->remoteId] = $remoteGroup;
        }

        $seen = [];
        $memberIds = new ScimMemberIdCache(
            $this->memberRepository->findAllScimIds(),
        );
        $this->sweepGroupsInternal(
            true,
            $continueOnError,
            $onProgress,
            $seen,
            [
                'byExternalId' => $byExternalId,
                'byRemoteId' => $byRemoteId,
            ],
            $memberIds,
        );
        $this->entityManager->flush();
    }

    /**
     * Reconcile every local member against a preloaded remote listing and delete sync-owned
     * remote accounts whose member is deleted or gone. Unchanged members are skipped without
     * taking a lock, refreshing, or writing. Local state changes are flushed in batches.
     *
     * @param list<Member>   $members
     * @param list<ScimUser> $remoteUsers
     *
     * @return array{deleted: int, goneAccounts: list<string>, updated: int}
     */
    public function reconcileUsers(
        array $members,
        array $remoteUsers,
        bool $dryRun = false,
    ): array {
        $localLidnrs = [];
        foreach ($members as $member) {
            if ($member->deleted) {
                continue;
            }

            $localLidnrs[$member->lidnr] = true;
        }

        $remoteByLidnr = [];
        $remoteByRemoteId = [];
        foreach ($remoteUsers as $remoteUser) {
            if (null !== $remoteUser->remoteId) {
                $remoteByRemoteId[$remoteUser->remoteId] = $remoteUser;
            }

            $lidnr = UserScimMapper::lidnrForUserName((string) $remoteUser->userName);
            if (null === $lidnr) {
                continue;
            }

            $remoteByLidnr[$lidnr] = $remoteUser;
        }

        $goneAccounts = [];
        $goneByRemoteId = [];
        foreach ($remoteUsers as $remoteUser) {
            if (null === $remoteUser->remoteId) {
                continue;
            }

            $lidnr = UserScimMapper::lidnrForUserName((string) $remoteUser->userName);
            if (
                null === $lidnr
                || isset($localLidnrs[$lidnr])
            ) {
                continue;
            }

            $goneAccounts[] = $remoteUser->userName;
            $goneByRemoteId[(string) $remoteUser->remoteId] = $remoteUser->userName;
        }

        if ($dryRun) {
            return [
                'deleted' => count($goneAccounts),
                'goneAccounts' => $goneAccounts,
                'updated' => 0,
            ];
        }

        $updated = 0;
        $pending = 0;
        $consecutiveFailures = 0;

        $updateTasks = [];
        $createTasks = [];

        foreach ($members as $member) {
            if ($member->deleted) {
                if (
                    null !== $member->scimId
                    && isset($remoteByRemoteId[$member->scimId])
                ) {
                    $remote = $remoteByRemoteId[$member->scimId];
                    if (
                        null !== $remote->remoteId
                        && !isset($goneByRemoteId[$remote->remoteId])
                    ) {
                        $goneByRemoteId[$remote->remoteId] = $remote->userName;
                    }
                }

                if ($this->clearMemberScimState($member)) {
                    ++$pending;
                }

                $consecutiveFailures = 0;

                continue;
            }

            $desired = $this->userMapper->map(UserScimSource::fromMember($member));
            $hash = $this->hash($desired->toArray());
            $remote = $remoteByLidnr[$member->lidnr] ?? null;
            if (
                null === $remote
                && null !== $member->scimId
            ) {
                $remote = $remoteByRemoteId[$member->scimId] ?? null;
            }

            if (
                null !== $remote
                && null !== $remote->remoteId
                && $member->scimId === $remote->remoteId
                && $member->scimHash === $hash
                && null !== $member->scimSyncedAt
                && $this->sameUser(
                    $desired,
                    $remote,
                )
            ) {
                $consecutiveFailures = 0;

                continue;
            }

            if (
                null !== $remote
                && null !== $remote->remoteId
            ) {
                if (
                    $this->sameUser(
                        $desired,
                        $remote,
                    )
                ) {
                    $member->scimId = $remote->remoteId;
                    $member->scimHash = $hash;
                    $member->scimSyncedAt = new DateTimeImmutable();
                    ++$updated;
                    ++$pending;
                    $consecutiveFailures = 0;

                    continue;
                }

                $updateTasks[$member->lidnr] = [
                    'member' => $member,
                    'desired' => $desired,
                    'hash' => $hash,
                    'remoteId' => $remote->remoteId,
                ];

                continue;
            }

            if (null !== $member->scimId) {
                $member->scimId = null;
                $member->scimHash = null;
                ++$pending;
            }

            $createTasks[$member->lidnr] = [
                'member' => $member,
                'desired' => $desired,
                'hash' => $hash,
            ];
        }

        foreach (
            array_chunk(
                $createTasks,
                self::HTTP_BATCH_SIZE,
                true,
            ) as $chunk
        ) {
            $desiredByKey = [];
            $keys = [];
            foreach ($chunk as $lidnr => $task) {
                $desiredByKey[$lidnr] = $task['desired'];
                $keys[] = 'user:' . $lidnr;
            }

            $results = $this->objectLock->synchronizeMany(
                $keys,
                fn (): array => $this->client->createUsers($desiredByKey),
            );

            foreach ($chunk as $lidnr => $task) {
                $outcome = $results[$lidnr] ?? new ScimException(
                    '/Users',
                    null,
                    true,
                    'the create batch returned no result',
                );
                if ($outcome instanceof ScimException) {
                    $this->recordUserSyncFailure(
                        $task['member'],
                        $outcome,
                        $consecutiveFailures,
                    );

                    continue;
                }

                if (null === $outcome->remoteId) {
                    $this->logger->error(
                        'The SCIM source returned success without a remote id for member {lidnr}.',
                        ['lidnr' => $task['member']->lidnr],
                    );

                    continue;
                }

                $member = $task['member'];
                $member->scimId = $outcome->remoteId;
                $member->scimHash = $task['hash'];
                $member->scimSyncedAt = new DateTimeImmutable();
                ++$updated;
                ++$pending;
                $consecutiveFailures = 0;
            }

            if ($pending < self::FLUSH_BATCH_SIZE) {
                continue;
            }

            $this->entityManager->flush();
            $pending = 0;
        }

        foreach (
            array_chunk(
                $updateTasks,
                self::HTTP_BATCH_SIZE,
                true,
            ) as $chunk
        ) {
            $desiredByRemoteId = [];
            $keys = [];
            foreach ($chunk as $lidnr => $task) {
                $desiredByRemoteId[$task['remoteId']] = $task['desired'];
                $keys[] = 'user:' . $lidnr;
            }

            $results = $this->objectLock->synchronizeMany(
                $keys,
                fn (): array => $this->client->updateUsers($desiredByRemoteId),
            );

            $fallbacks = [];
            foreach ($chunk as $lidnr => $task) {
                $outcome = $results[$task['remoteId']] ?? new ScimException(
                    '/Users/' . $task['remoteId'],
                    null,
                    true,
                    'the update batch returned no result',
                );
                if ($outcome instanceof ScimNotFoundException) {
                    $fallbacks[] = $task;

                    continue;
                }

                if ($outcome instanceof ScimException) {
                    $this->recordUserSyncFailure(
                        $task['member'],
                        $outcome,
                        $consecutiveFailures,
                    );

                    continue;
                }

                $member = $task['member'];
                $member->scimId = $outcome->remoteId ?? $task['remoteId'];
                $member->scimHash = $task['hash'];
                $member->scimSyncedAt = new DateTimeImmutable();
                ++$updated;
                ++$pending;
                $consecutiveFailures = 0;
            }

            foreach ($fallbacks as $task) {
                try {
                    $changed = $this->objectLock->synchronize(
                        'user:' . $task['member']->lidnr,
                        fn (): bool => $this->syncUserAgainstRemoteLocked(
                            $task['member'],
                            null,
                        ),
                    );
                    $consecutiveFailures = 0;
                } catch (ScimException $exception) {
                    $this->recordUserSyncFailure(
                        $task['member'],
                        $exception,
                        $consecutiveFailures,
                    );

                    continue;
                }

                if (!$changed) {
                    continue;
                }

                ++$updated;
                ++$pending;
            }

            if ($pending < self::FLUSH_BATCH_SIZE) {
                continue;
            }

            $this->entityManager->flush();
            $pending = 0;
        }

        if ($pending > 0) {
            $this->entityManager->flush();
        }

        $deleted = 0;
        foreach ($goneByRemoteId as $remoteId => $userName) {
            try {
                $this->client->deleteUser($remoteId);
                ++$deleted;
            } catch (ScimException $exception) {
                $this->logger->warning(
                    'SCIM reconciliation could not delete {userName}: {reason}',
                    [
                        'userName' => $userName,
                        'reason' => $exception->getMessage(),
                    ],
                );
            }
        }

        return [
            'deleted' => $deleted,
            'goneAccounts' => $goneAccounts,
            'updated' => $updated,
        ];
    }

    private function recordUserSyncFailure(
        Member $member,
        ScimException $exception,
        int &$consecutiveFailures,
    ): void {
        ++$consecutiveFailures;
        $this->logger->warning(
            'SCIM user sync failed for member {lidnr} (remote id {remoteId}): {reason}',
            [
                'lidnr' => $member->lidnr,
                'remoteId' => $member->scimId,
                'reason' => $exception->getMessage(),
            ],
        );

        if ($consecutiveFailures >= self::MAX_CONSECUTIVE_FAILURES) {
            throw new RuntimeException(
                sprintf(
                    'SCIM reconciliation stopped after %d consecutive user failures: %s',
                    $consecutiveFailures,
                    $exception->getMessage(),
                ),
                0,
                $exception,
            );
        }
    }

    private function syncUserAgainstRemoteLocked(
        Member $member,
        ?ScimUser $remote,
    ): bool {
        if (
            null !== $member->scimId
            || null !== $remote
        ) {
            try {
                $this->entityManager->refresh($member);
            } catch (EntityNotFoundException) {
                return false;
            }
        }

        if ($member->deleted) {
            return $this->clearMemberScimState($member);
        }

        $desired = $this->userMapper->map(UserScimSource::fromMember($member));
        $hash = $this->hash($desired->toArray());
        $remoteId = $remote?->remoteId;

        if (
            null !== $remoteId
            && $this->sameUser(
                $desired,
                $remote,
            )
        ) {
            $member->scimId = $remoteId;
            $member->scimHash = $hash;
            $member->scimSyncedAt = new DateTimeImmutable();

            return true;
        }

        $newRemoteId = null;
        if (null !== $remoteId) {
            try {
                $newRemoteId = $this->client->updateUser(
                    $remoteId,
                    $desired,
                )->remoteId;
            } catch (ScimNotFoundException) {
                $member->scimId = null;
                $member->scimHash = null;
                $newRemoteId = $this->client->createUser($desired)->remoteId;
            }
        } else {
            if (null !== $member->scimId) {
                $member->scimId = null;
                $member->scimHash = null;
            }

            $newRemoteId = $this->client->createUser($desired)->remoteId;
        }

        if (null === $newRemoteId) {
            $this->logger->error(
                'The SCIM source returned success without a remote id for member {lidnr}.',
                ['lidnr' => $member->lidnr],
            );

            return false;
        }

        $member->scimId = $newRemoteId;
        $member->scimHash = $hash;
        $member->scimSyncedAt = new DateTimeImmutable();

        return true;
    }

    private function clearMemberScimState(Member $member): bool
    {
        if (
            null === $member->scimId
            && null === $member->scimHash
            && null === $member->scimSyncedAt
        ) {
            return false;
        }

        $member->scimId = null;
        $member->scimHash = null;
        $member->scimSyncedAt = null;

        return true;
    }

    private function sameUser(
        ScimUser $left,
        ScimUser $right,
    ): bool {
        return $left->toArray() === $right->toArray();
    }

    /**
     * @param list<string> $left
     * @param list<string> $right
     */
    private function sameMemberSet(
        array $left,
        array $right,
    ): bool {
        $left = array_values(array_unique($left));
        $right = array_values(array_unique($right));
        if (count($left) !== count($right)) {
            return false;
        }

        sort($left);
        sort($right);

        return $left === $right;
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
        /** @var list<string> $groupKeys */
        $groupKeys = $this->objectLock->synchronize(
            'user:' . $lidnr,
            fn (): array => $this->syncUserLocked(
                $lidnr,
                $resyncGroupKeys,
                $resyncGroups,
                $fullRepair,
            ),
        );

        foreach (array_values(array_unique($groupKeys)) as $sourceKey) {
            $this->syncGroupInternal(
                $sourceKey,
                $fullRepair,
                $seen,
            );
        }
    }

    /**
     * @param list<string>|null $resyncGroupKeys
     *
     * @return list<string>
     */
    private function syncUserLocked(
        int $lidnr,
        ?array $resyncGroupKeys,
        bool $resyncGroups,
        bool $fullRepair,
    ): array {
        $member = $this->memberRepository->find($lidnr);
        if (null === $member) {
            $this->logger->debug(
                'SCIM sync skips member {lidnr}; they are no longer in the register.',
                ['lidnr' => $lidnr],
            );

            return [];
        }

        if ($member->deleted) {
            $this->deleteDeletedMember($member);
            if (!$resyncGroups) {
                return [];
            }

            return $resyncGroupKeys ?? $this->memberGroups->refsForMember($lidnr);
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

                return [];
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
            return [];
        }

        $groupKeys = $resyncGroupKeys ?? [];
        if (
            null === $resyncGroupKeys
            && $member->isExpired()
        ) {
            // Expiry changes group membership without a register write; an ordinary update
            // arriving after expiry must still resync the groups, or the expiry cron skips the
            // member because its scimSyncedAt is now newer than its expiration.
            $groupKeys = $this->memberGroups->refsForMember($lidnr);
        }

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

        return $groupKeys;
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
     * @param array<string, true>                                                                      $seen
     * @param array{byExternalId: array<string, ScimGroup>, byRemoteId: array<string, ScimGroup>}|null $remoteGroups
     */
    private function syncGroupInternal(
        string $sourceKey,
        bool $fullRepair,
        array &$seen,
        ?array $remoteGroups = null,
        ?ScimMemberIdCache $memberIds = null,
    ): void {
        if (isset($seen[$sourceKey])) {
            return;
        }

        $seen[$sourceKey] = true;

        /** @var list<string> $ancestorKeys */
        $ancestorKeys = $this->objectLock->synchronize(
            'group:' . $sourceKey,
            fn (): array => $this->syncGroupLocked(
                $sourceKey,
                $fullRepair,
                $remoteGroups,
                $memberIds,
            ),
        );

        if (null !== $remoteGroups) {
            // A remote reconciliation sweeps every group once; the containers are synced
            // later in the same pass and do not need an ancestor walk per child.
            return;
        }

        foreach ($ancestorKeys as $parentKey) {
            $this->syncGroupInternal(
                $parentKey,
                $fullRepair,
                $seen,
            );
        }
    }

    /**
     * @param array{byExternalId: array<string, ScimGroup>, byRemoteId: array<string, ScimGroup>}|null $remoteGroups
     *
     * @return list<string> source keys of the containers to resync after this push
     */
    private function syncGroupLocked(
        string $sourceKey,
        bool $fullRepair,
        ?array $remoteGroups = null,
        ?ScimMemberIdCache $memberIds = null,
    ): array {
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

                return [];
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

                return [];
            }

            $this->entityManager->persist($group);
            if (null === $remoteGroups) {
                $this->entityManager->flush();
            }
        }

        if ($group->derived) {
            $resolved ??= $this->groupResolver->resolve($sourceKey);
            if (null === $resolved) {
                return $this->deleteStaleDerivedGroupLocked($group);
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
        $remoteIds = $memberIds?->idsFor($memberLidnrs) ?? $this->memberRepository->findScimIds($memberLidnrs);
        $missing = array_values(array_diff(
            $memberLidnrs,
            array_keys($remoteIds),
        ));
        if ([] !== $missing) {
            foreach ($missing as $lidnr) {
                $memberSeen = [];
                $this->syncUserInternal(
                    $lidnr,
                    null,
                    false,
                    $fullRepair,
                    $memberSeen,
                );
            }

            $remoteIds = $this->memberRepository->findScimIds($memberLidnrs);
            if (null !== $memberIds) {
                $memberIds->add($remoteIds);
            }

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

                return [];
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

        $remoteGroup = null;
        if (null !== $remoteGroups) {
            $remoteGroup = $remoteGroups['byExternalId'][$externalId] ?? null;
            if (
                null === $remoteGroup
                && null !== $group->scimId
            ) {
                $remoteGroup = $remoteGroups['byRemoteId'][$group->scimId] ?? null;
            }
        }

        if (
            null === $remoteGroups
            && !$fullRepair
            && null !== $group->scimId
            && $group->scimHash === $hash
        ) {
            return [];
        }

        $previousMembers = is_array($group->scimMembers)
            ? $group->scimMembers
            : [];
        $membershipChanged = $previousMembers !== $newMembers;
        $changed = false;

        try {
            if (null !== $remoteGroups) {
                if (
                    null !== $remoteGroup
                    && null !== $remoteGroup->remoteId
                ) {
                    $remoteId = $remoteGroup->remoteId;
                    $adoptedId = $group->scimId !== $remoteId;
                    if ($adoptedId) {
                        $group->scimId = $remoteId;
                        $changed = true;
                    }

                    $metadataMatches = $remoteGroup->displayName === $displayName
                        && $remoteGroup->externalId === $externalId;
                    $membersMatch = $this->sameMemberSet(
                        $newMembers,
                        $remoteGroup->memberRemoteIds,
                    );

                    if (
                        $metadataMatches
                        && $membersMatch
                    ) {
                        if (
                            !$adoptedId
                            && $group->scimId === $remoteId
                            && $group->scimHash === $hash
                            && $group->scimMetadataHash === $metadataHash
                            && null !== $group->scimSyncedAt
                            && is_array($group->scimMembers)
                            && $this->sameMemberSet(
                                $group->scimMembers,
                                $newMembers,
                            )
                        ) {
                            return [];
                        }

                        $changed = true;
                    } elseif ($metadataMatches) {
                        $add = array_values(array_diff(
                            $newMembers,
                            $remoteGroup->memberRemoteIds,
                        ));
                        $remove = array_values(array_diff(
                            $remoteGroup->memberRemoteIds,
                            $newMembers,
                        ));
                        if (
                            [] !== $add
                            || [] !== $remove
                        ) {
                            $this->client->patchGroupMembers(
                                $remoteId,
                                $add,
                                $remove,
                            );
                            $changed = true;
                            $membershipChanged = true;
                        }
                    } else {
                        $this->client->updateGroup(
                            $remoteId,
                            $scimGroup,
                        );
                        $changed = true;
                        $membershipChanged = true;
                    }
                } elseif (null !== $group->scimId) {
                    $group->scimId = null;
                    $group->scimHash = null;
                    $group->scimMetadataHash = null;
                    $group->scimMembers = null;
                    $group->scimSyncedAt = null;
                }
            } elseif (null !== $group->scimId) {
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
            if (null === $remoteGroups) {
                $this->entityManager->flush();
            }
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

                return [];
            }

            $group->scimId = $created->remoteId;
            $changed = true;
            $membershipChanged = true;
        }

        if (!$changed) {
            return [];
        }

        $group->scimHash = $hash;
        $group->scimMetadataHash = $metadataHash;
        $group->scimMembers = $newMembers;
        $group->scimSyncedAt = new DateTimeImmutable();
        if (null === $remoteGroups) {
            $this->entityManager->flush();
        }

        $this->logger->info(
            'SCIM group {sourceKey} is in sync with remote id {remoteId}.',
            [
                'sourceKey' => $sourceKey,
                'remoteId' => $group->scimId,
            ],
        );

        if (
            null !== $remoteGroups
            || !$group->derived
            || !$membershipChanged
            || null === $group->id
        ) {
            return [];
        }

        return $this->groupRepository->findAncestorSourceKeys((int) $group->id);
    }

    /**
     * Deletes a derived group whose source key no longer resolves and its remote object, and
     * returns the containers whose membership may have included it.
     *
     * @return list<string>
     */
    private function deleteStaleDerivedGroupLocked(Group $group): array
    {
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

        return $ancestorKeys;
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
