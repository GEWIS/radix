<?php

declare(strict_types=1);

namespace App\Tests\Integration\Scim;

use App\Service\Scim\ScimEmail;
use App\Service\Scim\ScimGroup;
use App\Service\Scim\ScimOperation;
use App\Service\Scim\ScimUser;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bridge\PhpUnit\Attribute\DnsSensitive;

use function array_filter;
use function array_map;
use function array_values;
use function is_array;

/**
 * The full SCIM lifecycle against a real source: create, update, group membership both ways,
 * disable and delete, plus adoption on a duplicate create and the safety baseline around the
 * source's own admin account.
 */
#[Group('authentik')]
#[DnsSensitive]
final class AuthentikLifecycleTest extends AuthentikIntegrationTestCase
{
    public function testTheFullLifecycle(): void
    {
        $created = $this->client->createUser(
            new ScimUser(
                userName: 'm99001',
                externalId: '99001',
                givenName: 'Contract',
                familyName: 'Lifecycle',
                emails: [
                    new ScimEmail(
                        'lifecycle@example.com',
                        true,
                        'work',
                    ),
                ],
            ),
        );
        self::assertNotNull($created->remoteId);
        $this->rememberUser($created);

        $updated = $this->client->updateUser(
            $created->remoteId,
            new ScimUser(
                userName: 'm99001',
                externalId: '99001',
                givenName: 'Contract',
                familyName: 'Updated',
                emails: [
                    new ScimEmail(
                        'lifecycle-updated@example.com',
                        true,
                        'work',
                    ),
                ],
            ),
        );
        self::assertSame(
            $created->remoteId,
            $updated->remoteId,
        );

        $readBack = $this->findUserByExternalId('99001');
        self::assertNotNull($readBack);
        self::assertSame(
            'Updated',
            $readBack->familyName,
        );
        self::assertCount(
            1,
            $readBack->emails,
        );
        self::assertSame(
            'lifecycle-updated@example.com',
            $readBack->emails[0]->value,
        );

        $group = $this->client->createGroup(
            new ScimGroup(
                displayName: 'SCIM CI Group',
                externalId: 'ci-integration-group',
            ),
        );
        self::assertNotNull($group->remoteId);
        $this->rememberGroup($group);

        $joined = $this->client->patchGroupMembers(
            $group->remoteId,
            [$created->remoteId],
            [],
        );
        self::assertSame(
            [$created->remoteId],
            $joined->memberRemoteIds,
        );

        $left = $this->client->patchGroupMembers(
            $group->remoteId,
            [],
            [$created->remoteId],
        );
        self::assertSame(
            [],
            $left->memberRemoteIds,
        );

        $this->client->patchUser(
            $created->remoteId,
            [
                ScimOperation::replace(
                    'active',
                    false,
                ),
            ],
        );
        $disabled = $this->findUserByExternalId('99001');
        self::assertNotNull($disabled);
        self::assertFalse($disabled->active);

        // The teardown takes the user and the group away: the deletes are asserted here through
        // the reads, and a failing assertion above must not leak them into the shared source.
        $this->client->deleteUser($created->remoteId);
        self::assertNull($this->findUserByExternalId('99001'));

        $this->client->deleteGroup($group->remoteId);
        self::assertNull($this->findGroupByExternalId('ci-integration-group'));
    }

    public function testACreateWithTheSameUserNameAdoptsTheExistingUser(): void
    {
        $first = $this->client->createUser(
            new ScimUser(
                userName: 'm99002',
                externalId: '99002',
                givenName: 'Contract',
                familyName: 'Adoption',
                emails: [
                    new ScimEmail(
                        'adoption@example.com',
                        true,
                        'work',
                    ),
                ],
            ),
        );
        $this->rememberUser($first);
        $again = $this->client->createUser(
            new ScimUser(
                userName: 'm99002',
                externalId: '99002',
                givenName: 'Contract',
                familyName: 'Adoption',
                emails: [
                    new ScimEmail(
                        'adoption-2@example.com',
                        true,
                        'work',
                    ),
                ],
            ),
        );

        self::assertSame(
            $first->remoteId,
            $again->remoteId,
        );

        $readBack = $this->findUserByExternalId('99002');
        self::assertNotNull($readBack);
        self::assertCount(
            1,
            $readBack->emails,
        );
        self::assertSame(
            'adoption-2@example.com',
            $readBack->emails[0]->value,
        );
    }

    public function testTheBootstrapAdminAndItsGroupAreUntouched(): void
    {
        if ('' === $this->adminToken) {
            self::markTestSkipped(
                'SCIM_AUTHENTIK_ADMIN_TOKEN is not set; the safety baseline reads the admin API.',
            );
        }

        $adminBefore = $this->adminSnapshot();
        $adminsBefore = $this->adminsGroupMembers();

        // A name that imitates the admin account. The mapper's scheme never produces it, and
        // the source must keep it apart from the real admin through both the create and the
        // delete.
        $probe = $this->client->createUser(
            new ScimUser(
                userName: 'm-probe-admin',
                givenName: 'Probe',
                familyName: 'Admin',
                emails: [
                    new ScimEmail(
                        'probe-admin@example.com',
                        true,
                        'work',
                    ),
                ],
            ),
        );
        $this->rememberUser($probe);
        $this->client->deleteUser((string) $probe->remoteId);

        self::assertSame(
            $adminBefore,
            $this->adminSnapshot(),
        );
        self::assertSame(
            $adminsBefore,
            $this->adminsGroupMembers(),
        );
    }

    /**
     * The bootstrap admin as the admin API reports it: the SCIM endpoint returns only what the
     * source manages, so it cannot show the admin at all.
     *
     * @return array{pk: string, userName: string, isActive: bool}
     */
    private function adminSnapshot(): array
    {
        $data = $this->adminApi('/core/users/?username=akadmin');
        $results = $data['results'] ?? [];
        self::assertIsArray($results);
        self::assertCount(
            1,
            $results,
            'The bootstrap admin must exist for the baseline to mean anything.',
        );
        $user = $results[0];
        self::assertIsArray($user);

        return [
            'pk' => (string) $user['pk'],
            'userName' => (string) $user['username'],
            'isActive' => (bool) $user['is_active'],
        ];
    }

    /**
     * The members of the Admins group by user number, from the admin API. The list is paginated
     * and the group is not on the first page whenever the source holds more groups than a page,
     * so the pages are walked until it is found.
     *
     * @return list<string>
     */
    private function adminsGroupMembers(): array
    {
        $matches = [];
        $page = 1;
        $totalPages = 1;
        do {
            $data = $this->adminApi('/core/groups/?page=' . $page);
            $results = $data['results'] ?? [];
            self::assertIsArray($results);
            $matches = array_values(array_filter(
                $results,
                static fn (mixed $group): bool => is_array($group) && 'authentik Admins' === ($group['name'] ?? null),
            ));

            $pagination = $data['pagination'] ?? [];
            $totalPages = is_array($pagination)
                ? (int) ($pagination['total_pages'] ?? 1)
                : 1;
            ++$page;
        } while (
            $page <= $totalPages
            && [] === $matches
        );

        self::assertCount(
            1,
            $matches,
            'The Admins group must exist for the baseline to mean anything.',
        );
        $group = $matches[0];
        self::assertIsArray($group);
        $users = $group['users'] ?? [];
        self::assertIsArray($users);

        return array_values(array_map(
            static fn (int|string $id): string => (string) $id,
            $users,
        ));
    }
}
