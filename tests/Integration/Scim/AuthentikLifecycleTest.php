<?php

declare(strict_types=1);

namespace App\Tests\Integration\Scim;

use App\Service\Scim\ScimEmail;
use App\Service\Scim\ScimGroup;
use App\Service\Scim\ScimUser;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bridge\PhpUnit\Attribute\DnsSensitive;

/**
 * The full SCIM lifecycle against a real source: create, update, group membership both ways,
 * disable, delete and adoption on a duplicate create. Every assertion reads back through SCIM.
 */
#[Group('authentik')]
#[Group('scim')]
#[DnsSensitive]
final class AuthentikLifecycleTest extends AuthentikIntegrationTestCase
{
    public function testTheFullLifecycle(): void
    {
        $userName = $this->uniqueUserName();
        $externalId = $this->uniqueName('ext');
        $created = $this->rememberUser($this->client->createUser(
            new ScimUser(
                userName: $userName,
                externalId: $externalId,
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
        ));
        self::assertNotNull($created->remoteId);

        $updated = $this->client->updateUser(
            $created->remoteId,
            new ScimUser(
                userName: $userName,
                externalId: $externalId,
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

        $readBack = $this->findUserByExternalId($externalId);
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

        $groupName = $this->uniqueName('SCIM CI Group');
        $groupExternalId = 'ci-' . $groupName;
        $group = $this->rememberGroup($this->client->createGroup(
            new ScimGroup(
                displayName: $groupName,
                externalId: $groupExternalId,
            ),
        ));
        self::assertNotNull($group->remoteId);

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

        $this->client->updateUser(
            $created->remoteId,
            new ScimUser(
                userName: $userName,
                externalId: $externalId,
                givenName: 'Contract',
                familyName: 'Updated',
                emails: [
                    new ScimEmail(
                        'lifecycle-updated@example.com',
                        true,
                        'work',
                    ),
                ],
                active: false,
            ),
        );
        $disabled = $this->findUserByExternalId($externalId);
        self::assertNotNull($disabled);
        self::assertFalse($disabled->active);

        $this->client->deleteUser($created->remoteId);
        self::assertNull($this->findUserByExternalId($externalId));

        $this->client->deleteGroup($group->remoteId);
        self::assertNull($this->findGroupByExternalId($groupExternalId));
    }

    public function testACreateWithTheSameUserNameAdoptsTheExistingUser(): void
    {
        $userName = $this->uniqueUserName();
        $externalId = $this->uniqueName('ext');
        $first = $this->rememberUser($this->client->createUser(
            new ScimUser(
                userName: $userName,
                externalId: $externalId,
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
        ));
        $again = $this->client->createUser(
            new ScimUser(
                userName: $userName,
                externalId: $externalId,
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

        $readBack = $this->findUserByExternalId($externalId);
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
}
