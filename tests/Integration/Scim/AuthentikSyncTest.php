<?php

declare(strict_types=1);

namespace App\Tests\Integration\Scim;

use App\Command\Scim\ClearCommand;
use App\Repository\Association\MemberRepository;
use App\Repository\User\GroupRepository;
use App\Service\Scim\GroupScimMapper;
use App\Service\Scim\ScimEmail;
use App\Service\Scim\ScimGroup;
use App\Service\Scim\ScimGroupCatalog;
use App\Service\Scim\ScimGroupMembership;
use App\Service\Scim\ScimGroupResolver;
use App\Service\Scim\ScimMemberGroups;
use App\Service\Scim\ScimObjectLock;
use App\Service\Scim\ScimSyncCoordinator;
use App\Service\Scim\ScimUser;
use App\Service\Scim\UserScimMapper;
use App\Tests\Support\BuildsScimAdministration;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\LoggerInterface;
use Symfony\Bridge\PhpUnit\Attribute\DnsSensitive;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

use function array_slice;
use function in_array;

/**
 * The sync coordinator and the clear command against a real source: what the register contains
 * reaches the source as accounts and groups, a member the register stops considering active
 * leaves them, and clear removes what the sync owns and nothing else.
 */
#[Group('authentik')]
#[Group('scim')]
#[DnsSensitive]
final class AuthentikSyncTest extends AuthentikIntegrationTestCase
{
    use BuildsScimAdministration;

    public function testTheCoordinatorPushesTheAccountAndDeactivatesItWhenTheMemberGoesInactive(): void
    {
        $member = self::getContainer()->get(MemberRepository::class)->findAll()[0];
        self::assertNotNull($member);

        $this->coordinator()->syncUser($member->lidnr);

        $pushed = $this->findUserByExternalId((string) $member->lidnr);
        self::assertNotNull($pushed);
        $this->rememberUser($pushed);
        self::assertSame(
            'm' . $member->lidnr,
            $pushed->userName,
        );
        self::assertTrue($pushed->active);

        $this->hideMember($member->lidnr);
        $this->coordinator()->syncUser($member->lidnr);

        $pushed = $this->findUserByExternalId((string) $member->lidnr);
        self::assertNotNull($pushed);
        self::assertFalse($pushed->active);
    }

    public function testACustomGroupPushesTheUnionOfItsMembers(): void
    {
        $members = array_slice(
            self::getContainer()->get(MemberRepository::class)->findAll(),
            0,
            2,
        );
        self::assertCount(
            2,
            $members,
        );

        $coordinator = $this->coordinator();
        foreach ($members as $member) {
            $coordinator->syncUser($member->lidnr);
            $user = $this->findUserByExternalId((string) $member->lidnr);
            self::assertNotNull($user);
            $this->rememberUser($user);
        }

        $child = $this->aCustomGroup(
            null,
            $this->uniqueName('SCIM live child'),
        );
        $child->addMember($members[1]);
        $this->entityManager->flush();

        $parent = $this->aCustomGroup(
            null,
            $this->uniqueName('SCIM live parent'),
        );
        $parent->addMember($members[0]);
        $parent->addNestedGroup($child);
        $this->entityManager->flush();

        $coordinator->syncGroup((string) $parent->sourceKey);

        $pushed = $this->findGroupByExternalId('GROUP:' . $parent->id);
        self::assertNotNull($pushed);
        $this->rememberGroup($pushed);
        self::assertEqualsCanonicalizing(
            [
                'm' . $members[0]->lidnr,
                'm' . $members[1]->lidnr,
            ],
            $this->userNamesOf($pushed->memberRemoteIds),
        );
    }

    public function testTheClearCommandRemovesWhatTheSyncOwnsAndNothingElse(): void
    {
        $member = self::getContainer()->get(MemberRepository::class)->findAll()[0];
        self::assertNotNull($member);
        $coordinator = $this->coordinator();
        $coordinator->syncUser($member->lidnr);

        $pushedUser = $this->findUserByExternalId((string) $member->lidnr);
        self::assertNotNull($pushedUser);
        $this->rememberUser($pushedUser);

        $group = $this->aCustomGroup(
            null,
            $this->uniqueName('SCIM live group'),
        );
        $group->addMember($member);
        $this->entityManager->flush();
        $coordinator->syncGroup((string) $group->sourceKey);

        $pushedGroup = $this->findGroupByExternalId('GROUP:' . $group->id);
        self::assertNotNull($pushedGroup);
        $this->rememberGroup($pushedGroup);

        $suffix = $this->uniqueUserName('native-');
        $nativeUser = $this->client->createUser(
            new ScimUser(
                userName: $suffix,
                externalId: $suffix,
                givenName: 'Native',
                familyName: 'Probe',
                emails: [
                    new ScimEmail(
                        $suffix . '@example.com',
                        true,
                        'work',
                    ),
                ],
            ),
        );
        $this->rememberUser($nativeUser);

        $groupSuffix = $this->uniqueName('Native probe');
        $nativeGroup = $this->client->createGroup(
            new ScimGroup(
                displayName: $groupSuffix,
                externalId: 'native-' . $groupSuffix,
            ),
        );
        $this->rememberGroup($nativeGroup);

        $command = new ClearCommand(
            $this->client,
            $this->endpoint,
            'test',
        );
        $command->run(
            new ArrayInput([]),
            new BufferedOutput(),
        );

        self::assertNull($this->findUserByExternalId((string) $member->lidnr));
        self::assertNull($this->findGroupByExternalId('GROUP:' . $group->id));
        self::assertNotNull($this->findUserByExternalId($suffix));
        self::assertNotNull($this->findGroupByExternalId('native-' . $groupSuffix));
    }

    /**
     * @param list<string> $remoteIds
     *
     * @return list<string>
     */
    private function userNamesOf(array $remoteIds): array
    {
        $names = [];
        foreach ($this->client->listUsers() as $user) {
            if (
                null === $user->remoteId
                || !in_array(
                    (string) $user->remoteId,
                    $remoteIds,
                    true,
                )
            ) {
                continue;
            }

            $names[] = (string) $user->userName;
        }

        return $names;
    }

    private function coordinator(): ScimSyncCoordinator
    {
        $container = self::getContainer();

        return new ScimSyncCoordinator(
            $this->client,
            $container->get(UserScimMapper::class),
            $container->get(GroupScimMapper::class),
            $container->get(ScimGroupResolver::class),
            $container->get(ScimGroupCatalog::class),
            $container->get(ScimGroupMembership::class),
            $container->get(ScimMemberGroups::class),
            $container->get(GroupRepository::class),
            $container->get(MemberRepository::class),
            $this->entityManager,
            $container->get(ScimObjectLock::class),
            self::createStub(LoggerInterface::class),
        );
    }
}
