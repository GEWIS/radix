<?php

declare(strict_types=1);

namespace App\Tests\MessageHandler\Scim;

use App\Exception\Scim\ScimException;
use App\Service\Scim\ScimClientInterface;
use App\Service\Scim\ScimGroup;
use App\Service\Scim\ScimUser;
use Throwable;

use function preg_match;

/**
 * An in-memory stand-in for the SCIM source for handler tests.
 *
 * It records every call; each call's outcome is configurable, so a test can force the
 * not-found or failure path.
 */
final class FakeScimClient implements ScimClientInterface
{
    /** @var list<string> */
    public array $calls = [];

    /**
     * The id the next create returns. Every create moves it on by one, so two creates in one test
     * get ids that tell them apart; a test may overwrite it to pin the id a recreate must take.
     */
    public ?string $nextUserId = 'user-remote-1';
    public ?string $nextGroupId = 'group-remote-1';

    public ?Throwable $createUserFailure = null;
    public ?Throwable $updateUserFailure = null;
    public ?Throwable $createGroupFailure = null;
    public ?Throwable $updateGroupFailure = null;
    public ?Throwable $deleteUserFailure = null;
    public ?Throwable $patchGroupMembersFailure = null;

    /**
     * What the source reports as a group's current membership on a read.
     *
     * @var list<string>
     */
    public array $reportedMembership = [];

    /** @var list<ScimUser> */
    public array $createdUsers = [];

    /** @var list<array{0: string, 1: ScimUser}> */
    public array $updatedUsers = [];

    /** @var list<ScimGroup> */
    public array $createdGroups = [];

    /** @var list<array{0: string, 1: ScimGroup}> */
    public array $updatedGroups = [];

    /**
     * The membership patches applied, in order.
     *
     * @var list<array{0: list<string>, 1: list<string>}>
     */
    public array $patches = [];

    /**
     * Forgets the recorded calls and pushes, so a test can isolate a single handler invocation.
     */
    public function reset(): void
    {
        $this->calls = [];
        $this->createdUsers = [];
        $this->updatedUsers = [];
        $this->createdGroups = [];
        $this->updatedGroups = [];
        $this->patches = [];
    }

    /**
     * What the source reports when its user list is read.
     *
     * @var list<ScimUser>
     */
    public array $listedUsers = [];

    /**
     * What the source reports when its group list is read.
     *
     * @var list<ScimGroup>
     */
    public array $listedGroups = [];

    /**
     * The remote ids passed to the deletes, in order.
     *
     * @var list<string>
     */
    public array $deletedUsers = [];

    /**
     * The remote ids passed to the deletes, in order.
     *
     * @var list<string>
     */
    public array $deletedGroups = [];

    public function createUser(ScimUser $user): ScimUser
    {
        $this->calls[] = 'createUser';
        if (null !== $this->createUserFailure) {
            throw $this->createUserFailure;
        }

        $this->createdUsers[] = $user;

        return new ScimUser(
            userName: $user->userName,
            externalId: $user->externalId,
            givenName: $user->givenName,
            familyName: $user->familyName,
            formattedName: $user->formattedName,
            emails: $user->emails,
            active: $user->active,
            remoteId: $this->takeUserId(),
        );
    }

    public function updateUser(
        string $remoteId,
        ScimUser $user,
    ): ScimUser {
        $this->calls[] = 'updateUser';
        if (null !== $this->updateUserFailure) {
            throw $this->updateUserFailure;
        }

        $this->updatedUsers[] = [
            $remoteId,
            $user,
        ];

        return new ScimUser(
            userName: $user->userName,
            externalId: $user->externalId,
            givenName: $user->givenName,
            familyName: $user->familyName,
            formattedName: $user->formattedName,
            emails: $user->emails,
            active: $user->active,
            remoteId: $remoteId,
        );
    }

    /**
     * @param array<int|string, ScimUser> $users
     *
     * @return array<int|string, ScimUser|ScimException>
     */
    public function createUsers(array $users): array
    {
        $results = [];
        foreach ($users as $key => $user) {
            try {
                $results[$key] = $this->createUser($user);
            } catch (ScimException $exception) {
                $results[$key] = $exception;
            }
        }

        return $results;
    }

    /**
     * @param array<string, ScimUser> $users
     *
     * @return array<string, ScimUser|ScimException>
     */
    public function updateUsers(array $users): array
    {
        $results = [];
        foreach ($users as $remoteId => $user) {
            try {
                $results[$remoteId] = $this->updateUser(
                    $remoteId,
                    $user,
                );
            } catch (ScimException $exception) {
                $results[$remoteId] = $exception;
            }
        }

        return $results;
    }

    public function deleteUser(string $remoteId): void
    {
        $this->calls[] = 'deleteUser';
        if (null !== $this->deleteUserFailure) {
            throw $this->deleteUserFailure;
        }

        $this->deletedUsers[] = $remoteId;
    }

    /**
     * @return iterable<ScimUser>
     */
    public function listUsers(): iterable
    {
        $this->calls[] = 'listUsers';

        return $this->listedUsers;
    }

    public function createGroup(ScimGroup $group): ScimGroup
    {
        $this->calls[] = 'createGroup';
        if (null !== $this->createGroupFailure) {
            throw $this->createGroupFailure;
        }

        $this->createdGroups[] = $group;

        return new ScimGroup(
            displayName: $group->displayName,
            externalId: $group->externalId,
            memberRemoteIds: $group->memberRemoteIds,
            remoteId: $this->takeGroupId(),
        );
    }

    public function updateGroup(
        string $remoteId,
        ScimGroup $group,
    ): ScimGroup {
        $this->calls[] = 'updateGroup';
        if (null !== $this->updateGroupFailure) {
            throw $this->updateGroupFailure;
        }

        $this->updatedGroups[] = [
            $remoteId,
            $group,
        ];

        return new ScimGroup(
            displayName: $group->displayName,
            externalId: $group->externalId,
            memberRemoteIds: $group->memberRemoteIds,
            remoteId: $remoteId,
        );
    }

    /**
     * @param list<string> $addRemoteIds
     * @param list<string> $removeRemoteIds
     */
    public function patchGroupMembers(
        string $remoteId,
        array $addRemoteIds,
        array $removeRemoteIds,
    ): ScimGroup {
        $this->calls[] = 'patchGroupMembers';
        if (null !== $this->patchGroupMembersFailure) {
            throw $this->patchGroupMembersFailure;
        }

        if (
            [] !== $addRemoteIds
            || [] !== $removeRemoteIds
        ) {
            $this->patches[] = [
                $addRemoteIds,
                $removeRemoteIds,
            ];
        }

        return new ScimGroup(
            displayName: '',
            memberRemoteIds: $this->reportedMembership,
        );
    }

    public function deleteGroup(string $remoteId): void
    {
        $this->calls[] = 'deleteGroup';
        $this->deletedGroups[] = $remoteId;
    }

    /**
     * @return iterable<ScimGroup>
     */
    public function listGroups(): iterable
    {
        $this->calls[] = 'listGroups';

        return $this->listedGroups;
    }

    private function takeUserId(): ?string
    {
        $id = $this->nextUserId;
        if (
            null !== $id
            && 1 === preg_match(
                '/^(.+?)(\d+)$/',
                $id,
                $matches,
            )
        ) {
            $this->nextUserId = $matches[1] . (string) ((int) $matches[2] + 1);
        }

        return $id;
    }

    private function takeGroupId(): ?string
    {
        $id = $this->nextGroupId;
        if (
            null !== $id
            && 1 === preg_match(
                '/^(.+?)(\d+)$/',
                $id,
                $matches,
            )
        ) {
            $this->nextGroupId = $matches[1] . (string) ((int) $matches[2] + 1);
        }

        return $id;
    }
}
