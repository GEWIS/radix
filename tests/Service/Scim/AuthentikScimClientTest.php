<?php

declare(strict_types=1);

namespace App\Tests\Service\Scim;

use App\Exception\Scim\ScimConflictException;
use App\Exception\Scim\ScimException;
use App\Exception\Scim\ScimNotFoundException;
use App\Service\Scim\AuthentikEndpoint;
use App\Service\Scim\AuthentikScimClient;
use App\Service\Scim\ScimEmail;
use App\Service\Scim\ScimGroup;
use App\Service\Scim\ScimUser;
use DateTimeImmutable;
use DateTimeZone;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\ResponseInterface;

use function array_map;
use function iterator_to_array;
use function json_decode;
use function json_encode;
use function parse_str;
use function parse_url;
use function rawurlencode;
use function str_repeat;
use function strlen;

use const PHP_URL_QUERY;

/**
 * The responses are built inline in the shape the SCIM source returns; they are the behavioral
 * contract, and the request side is asserted as strictly as the SCIM spec allows.
 */
#[CoversClass(AuthentikScimClient::class)]
final class AuthentikScimClientTest extends TestCase
{
    private const string BASE_URL = 'https://scim.test/v2';
    private const string TOKEN = 'test-secret-token';
    private const string USER_ID = '9b2f4a1e-7c3d-4e5f-8a6b-1c2d3e4f5a6b';
    private const string GROUP_ID = '4d8e2f1a-6b7c-4d9e-af01-2b3c4d5e6f70';

    public function testCreatingSendsTheScimPayloadAndReturnsTheRemoteId(): void
    {
        $create = new MockResponse(
            self::json(self::userResource(self::USER_ID)),
            ['http_code' => 201],
        );
        $created = $this->client([$create])->createUser(self::probeUser());

        self::assertSame(
            self::USER_ID,
            $created->remoteId,
        );
        self::assertSame(
            'm90001',
            $created->userName,
        );
        self::assertSame(
            '90001',
            $created->externalId,
        );
        self::assertTrue($created->active);
        self::assertCount(
            1,
            $created->emails,
        );
        self::assertSame(
            'm90001@example.org',
            $created->emails[0]->value,
        );
        self::assertTrue($created->emails[0]->primary);
        self::assertSame(
            'work',
            $created->emails[0]->type,
        );

        self::assertSame(
            'POST',
            $create->getRequestMethod(),
        );
        self::assertSame(
            self::BASE_URL . '/Users',
            $create->getRequestUrl(),
        );
        $options = $create->getRequestOptions();
        self::assertContains(
            'Authorization: Bearer ' . self::TOKEN,
            $options['headers'],
        );
        self::assertContains(
            'Accept: application/scim+json',
            $options['headers'],
        );
        self::assertContains(
            'Content-Type: application/scim+json',
            $options['headers'],
        );
        $payload = json_decode(
            (string) $options['body'],
            true,
        );
        self::assertSame(
            [ScimUser::SCHEMA],
            $payload['schemas'],
        );
        self::assertSame(
            'm90001',
            $payload['userName'],
        );
        self::assertSame(
            '90001',
            $payload['externalId'],
        );
        self::assertSame(
            [
                'formatted' => 'SCIM Probe',
                'givenName' => 'SCIM',
                'familyName' => 'Probe',
            ],
            $payload['name'],
        );
        self::assertSame(
            [
                [
                    'value' => 'm90001@example.org',
                    'type' => 'work',
                    'primary' => true,
                ],
            ],
            $payload['emails'],
        );
        self::assertTrue($payload['active']);
    }

    public function testCreatingUsersRunsOneRequestPerKeyAndReturnsPerItemIds(): void
    {
        $first = new MockResponse(
            self::json(self::userResource('user-1')),
            ['http_code' => 201],
        );
        $second = new MockResponse(
            self::json(self::userResource('user-2')),
            ['http_code' => 201],
        );

        $results = $this->client([$first, $second])->createUsers([
            90001 => self::probeUser(),
            90002 => self::probeUser(),
        ]);

        self::assertInstanceOf(
            ScimUser::class,
            $results[90001],
        );
        self::assertInstanceOf(
            ScimUser::class,
            $results[90002],
        );
        self::assertSame(
            'user-1',
            $results[90001]->remoteId,
        );
        self::assertSame(
            'user-2',
            $results[90002]->remoteId,
        );
        self::assertSame(
            'POST',
            $first->getRequestMethod(),
        );
        self::assertSame(
            'POST',
            $second->getRequestMethod(),
        );
        self::assertSame(
            self::BASE_URL . '/Users',
            $first->getRequestUrl(),
        );
        self::assertSame(
            self::BASE_URL . '/Users',
            $second->getRequestUrl(),
        );
    }

    public function testCreatingUsersAdoptsAConflictWithoutStoppingTheBatch(): void
    {
        $conflict = new MockResponse(
            self::errorBody(
                409,
                'User with this value already exists.',
            ),
            ['http_code' => 409],
        );
        $created = new MockResponse(
            self::json(self::userResource('user-2')),
            ['http_code' => 201],
        );
        $lookup = new MockResponse(
            self::json(self::listEnvelope([self::userResource(self::USER_ID)], 1)),
            ['http_code' => 200],
        );
        $update = new MockResponse(
            self::json(self::userResource(self::USER_ID)),
            ['http_code' => 200],
        );

        $results = $this->client([$conflict, $created, $lookup, $update])->createUsers([
            90001 => self::probeUser(),
            90002 => self::probeUser(),
        ]);

        self::assertInstanceOf(
            ScimUser::class,
            $results[90001],
        );
        self::assertInstanceOf(
            ScimUser::class,
            $results[90002],
        );
        self::assertSame(
            self::USER_ID,
            $results[90001]->remoteId,
        );
        self::assertSame(
            'user-2',
            $results[90002]->remoteId,
        );
    }

    public function testUpdatingUsersReturnsPerItemFailuresWithoutAbortingTheBatch(): void
    {
        $found = new MockResponse(
            self::json(self::userResource(self::USER_ID)),
            ['http_code' => 200],
        );
        $missing = new MockResponse(
            self::errorBody(
                404,
                'User not found.',
            ),
            ['http_code' => 404],
        );

        $results = $this->client([$found, $missing])->updateUsers([
            self::USER_ID => self::probeUser(),
            'missing-id' => self::probeUser(),
        ]);

        self::assertInstanceOf(
            ScimUser::class,
            $results[self::USER_ID],
        );
        self::assertSame(
            self::USER_ID,
            $results[self::USER_ID]->remoteId,
        );
        self::assertInstanceOf(
            ScimNotFoundException::class,
            $results['missing-id'],
        );
        self::assertSame(
            'PUT',
            $found->getRequestMethod(),
        );
        self::assertSame(
            self::BASE_URL . '/Users/' . self::USER_ID,
            $found->getRequestUrl(),
        );
        self::assertSame(
            'PUT',
            $missing->getRequestMethod(),
        );
        self::assertSame(
            self::BASE_URL . '/Users/missing-id',
            $missing->getRequestUrl(),
        );
    }

    public function testCreateAdoptsAnExistingUserOnConflict(): void
    {
        $conflict = new MockResponse(
            self::errorBody(
                409,
                'User with this value already exists.',
            ),
            ['http_code' => 409],
        );
        $lookup = new MockResponse(
            self::json(self::listEnvelope([self::userResource(self::USER_ID)], 1)),
            ['http_code' => 200],
        );
        $update = new MockResponse(
            self::json(self::userResource(self::USER_ID)),
            ['http_code' => 200],
        );
        $created = $this->client([$conflict, $lookup, $update])->createUser(self::probeUser());

        self::assertSame(
            self::BASE_URL . '/Users?filter=' . rawurlencode('userName eq "m90001"'),
            $lookup->getRequestUrl(),
        );
        self::assertSame(
            'PUT',
            $update->getRequestMethod(),
        );
        self::assertSame(
            self::BASE_URL . '/Users/' . self::USER_ID,
            $update->getRequestUrl(),
        );
        self::assertSame(
            self::USER_ID,
            $created->remoteId,
        );
    }

    public function testCreateThrowsTheConflictWhenNoExistingUserIsFound(): void
    {
        $conflict = new MockResponse(
            self::errorBody(
                409,
                'User with this value already exists.',
            ),
            ['http_code' => 409],
        );
        $empty = new MockResponse(
            self::json(self::listEnvelope([], 0)),
            ['http_code' => 200],
        );

        try {
            $this->client([$conflict, $empty])->createUser(self::probeUser());
            self::fail('The conflict must surface as ScimConflictException.');
        } catch (ScimConflictException $exception) {
            self::assertSame(
                409,
                $exception->status,
            );
            self::assertFalse($exception->retryable);
        }
    }

    public function testUpdatePutsTheFullPayload(): void
    {
        $put = new MockResponse(
            self::json(self::userResource(self::USER_ID)),
            ['http_code' => 200],
        );
        $updated = $this->client([$put])->updateUser(
            self::USER_ID,
            self::probeUser(),
        );

        self::assertSame(
            'PUT',
            $put->getRequestMethod(),
        );
        self::assertSame(
            self::BASE_URL . '/Users/' . self::USER_ID,
            $put->getRequestUrl(),
        );
        self::assertSame(
            self::USER_ID,
            $updated->remoteId,
        );
        $payload = json_decode(
            (string) $put->getRequestOptions()['body'],
            true,
        );
        self::assertSame(
            'm90001',
            $payload['userName'],
        );
        self::assertSame(
            '90001',
            $payload['externalId'],
        );
    }

    public function testUpdateSurfacesAVanishedUserAsNotFound(): void
    {
        $notFound = new MockResponse(
            self::errorBody(
                404,
                'User not found.',
            ),
            ['http_code' => 404],
        );
        try {
            $this->client([$notFound])->updateUser(
                '00000000-0000-4000-8000-000000000000',
                self::probeUser(),
            );
            self::fail('The 404 must surface as ScimNotFoundException.');
        } catch (ScimNotFoundException $exception) {
            self::assertSame(
                404,
                $exception->status,
            );
            self::assertFalse($exception->retryable);
            self::assertSame(
                'User not found.',
                $exception->detail,
            );
        }
    }

    public function testDeleteIsANoOpOnceTheRemoteUserIsGone(): void
    {
        $deleted = new MockResponse(
            '',
            ['http_code' => 204],
        );
        $gone = new MockResponse(
            self::errorBody(
                404,
                'User not found.',
            ),
            ['http_code' => 404],
        );
        $client = $this->client([$deleted, $gone]);

        $client->deleteUser(self::USER_ID);
        $client->deleteUser(self::USER_ID);

        self::assertSame(
            'DELETE',
            $deleted->getRequestMethod(),
        );
        self::assertSame(
            self::BASE_URL . '/Users/' . self::USER_ID,
            $deleted->getRequestUrl(),
        );
    }

    #[DataProvider('unsafeUserNames')]
    public function testUserAdoptionScansTheListWhenTheNameNeedsEscaping(string $userName): void
    {
        // A value with a quote, a backslash or a control character cannot be embedded in the
        // filter expression, so the full list is scanned instead.
        $conflict = new MockResponse(
            self::errorBody(
                409,
                'User with this value already exists.',
            ),
            ['http_code' => 409],
        );
        $list = new MockResponse(
            self::json(self::listEnvelope([
                self::userResource(
                    'user-1',
                    'm90000',
                    '90000',
                ),
                self::userResource(
                    self::USER_ID,
                    $userName,
                    '90001',
                ),
            ], 2)),
            ['http_code' => 200],
        );
        $update = new MockResponse(
            self::json(self::userResource(self::USER_ID, $userName, '90001')),
            ['http_code' => 200],
        );
        $created = $this->client([$conflict, $list, $update])->createUser(
            new ScimUser(
                userName: $userName,
                externalId: '90001',
            ),
        );

        self::assertSame(
            self::BASE_URL . '/Users?startIndex=1',
            $list->getRequestUrl(),
        );
        self::assertSame(
            'PUT',
            $update->getRequestMethod(),
        );
        self::assertSame(
            self::BASE_URL . '/Users/' . self::USER_ID,
            $update->getRequestUrl(),
        );
        self::assertSame(
            self::USER_ID,
            $created->remoteId,
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unsafeUserNames(): iterable
    {
        yield 'a quote' => [
            'm9"001',
        ];

        yield 'a backslash' => [
            'm9\\001',
        ];

        yield 'a control character' => [
            "m9\n001",
        ];
    }

    public function testCreatingSendsUnicodeUnescaped(): void
    {
        $created = new MockResponse(
            self::json(self::userResource(self::USER_ID, 'm90040', '90040')),
            ['http_code' => 201],
        );
        $user = new ScimUser(
            userName: 'm90040',
            givenName: 'Zoë',
            familyName: 'Müller-Schäfer 田中太郎',
            formattedName: 'Zoë Müller-Schäfer 田中太郎',
        );
        $this->client([$created])->createUser($user);

        $body = (string) $created->getRequestOptions()['body'];
        self::assertStringContainsString(
            'Zoë',
            $body,
        );
        self::assertStringContainsString(
            'Müller-Schäfer 田中太郎',
            $body,
        );
    }

    public function testCreatingAGroupSendsTheScimPayloadAndReturnsTheRemoteId(): void
    {
        $create = new MockResponse(
            self::json(self::groupResource(self::GROUP_ID)),
            ['http_code' => 201],
        );
        $created = $this->client([$create])->createGroup(self::probeGroup());

        self::assertSame(
            self::GROUP_ID,
            $created->remoteId,
        );
        self::assertSame(
            'SCIM Probe Group',
            $created->displayName,
        );
        self::assertSame(
            [],
            $created->memberRemoteIds,
        );

        self::assertSame(
            'POST',
            $create->getRequestMethod(),
        );
        self::assertSame(
            self::BASE_URL . '/Groups',
            $create->getRequestUrl(),
        );
        $options = $create->getRequestOptions();
        self::assertContains(
            'Authorization: Bearer ' . self::TOKEN,
            $options['headers'],
        );
        self::assertContains(
            'Accept: application/scim+json',
            $options['headers'],
        );
        self::assertContains(
            'Content-Type: application/scim+json',
            $options['headers'],
        );
        $payload = json_decode(
            (string) $options['body'],
            true,
        );
        self::assertSame(
            [ScimGroup::SCHEMA],
            $payload['schemas'],
        );
        self::assertSame(
            'SCIM Probe Group',
            $payload['displayName'],
        );
        self::assertSame(
            [],
            $payload['members'],
        );
        self::assertSame(
            'committee:probe',
            $payload['externalId'],
        );
    }

    public function testUpdatePutsTheFullGroupPayload(): void
    {
        $put = new MockResponse(
            self::json(self::groupResource(self::GROUP_ID, 'SCIM Probe Group', ['member-1'])),
            ['http_code' => 200],
        );
        $patch = new MockResponse(
            self::json(self::groupResource(self::GROUP_ID, 'SCIM Probe Group')),
            ['http_code' => 200],
        );
        $group = $this->client([$put, $patch])->updateGroup(
            self::GROUP_ID,
            self::probeGroup(),
        );

        self::assertSame(
            'PUT',
            $put->getRequestMethod(),
        );
        self::assertSame(
            self::BASE_URL . '/Groups/' . self::GROUP_ID,
            $put->getRequestUrl(),
        );
        $payload = json_decode(
            (string) $put->getRequestOptions()['body'],
            true,
        );
        self::assertSame(
            'SCIM Probe Group',
            $payload['displayName'],
        );
        self::assertSame(
            [],
            $payload['members'],
        );
        self::assertSame(
            'committee:probe',
            $payload['externalId'],
        );

        // Authentik leaves existing members in place when the PUT names none, so the client
        // removes them with a PATCH and returns the reconciled state.
        self::assertSame(
            'PATCH',
            $patch->getRequestMethod(),
        );
        self::assertSame(
            self::BASE_URL . '/Groups/' . self::GROUP_ID,
            $patch->getRequestUrl(),
        );
        self::assertSame(
            [],
            $group->memberRemoteIds,
        );
    }

    public function testDeleteIsANoOpOnceTheRemoteGroupIsGone(): void
    {
        $deleted = new MockResponse(
            '',
            ['http_code' => 204],
        );
        $gone = new MockResponse(
            self::errorBody(
                404,
                'Group not found.',
            ),
            ['http_code' => 404],
        );
        $client = $this->client([$deleted, $gone]);

        $client->deleteGroup(self::GROUP_ID);
        $client->deleteGroup(self::GROUP_ID);

        self::assertSame(
            'DELETE',
            $deleted->getRequestMethod(),
        );
        self::assertSame(
            self::BASE_URL . '/Groups/' . self::GROUP_ID,
            $deleted->getRequestUrl(),
        );
    }

    public function testGroupMembershipIsPatchedWithAddAndRemoveOperations(): void
    {
        $patch = new MockResponse(
            self::json(self::groupResource(self::GROUP_ID, 'SCIM Probe Group', ['member-1', 'member-2'])),
            ['http_code' => 200],
        );
        $group = $this->client([$patch])->patchGroupMembers(
            self::GROUP_ID,
            [
                'member-1',
                'member-2',
            ],
            ['member-3'],
        );

        self::assertSame(
            'PATCH',
            $patch->getRequestMethod(),
        );
        self::assertSame(
            self::BASE_URL . '/Groups/' . self::GROUP_ID,
            $patch->getRequestUrl(),
        );
        $payload = json_decode(
            (string) $patch->getRequestOptions()['body'],
            true,
        );
        self::assertSame(
            [
                [
                    'op' => 'add',
                    'path' => 'members',
                    'value' => [
                        ['value' => 'member-1'],
                        ['value' => 'member-2'],
                    ],
                ],
                [
                    'op' => 'remove',
                    'path' => 'members',
                    'value' => [
                        ['value' => 'member-3'],
                    ],
                ],
            ],
            $payload['Operations'],
        );
        self::assertSame(
            [
                'member-1',
                'member-2',
            ],
            $group->memberRemoteIds,
        );
    }

    public function testPatchingMembershipWithoutADeltaFallsBackToAGet(): void
    {
        $read = new MockResponse(
            self::json(self::groupResource(self::GROUP_ID)),
            ['http_code' => 200],
        );
        $group = $this->client([$read])->patchGroupMembers(
            self::GROUP_ID,
            [],
            [],
        );

        self::assertSame(
            'GET',
            $read->getRequestMethod(),
        );
        self::assertSame(
            self::BASE_URL . '/Groups/' . self::GROUP_ID,
            $read->getRequestUrl(),
        );
        self::assertSame(
            [],
            $group->memberRemoteIds,
        );
    }

    public function testGroupCreateAdoptsAnExistingGroupOnConflict(): void
    {
        $conflict = new MockResponse(
            self::errorBody(
                409,
                'Group with this value already exists.',
            ),
            ['http_code' => 409],
        );
        $lookup = new MockResponse(
            self::json(self::listEnvelope([self::groupResource(self::GROUP_ID)], 1)),
            ['http_code' => 200],
        );
        $update = new MockResponse(
            self::json(self::groupResource(self::GROUP_ID)),
            ['http_code' => 200],
        );
        $group = $this->client([$conflict, $lookup, $update])->createGroup(self::probeGroup());

        self::assertSame(
            self::BASE_URL . '/Groups?filter=' . rawurlencode('displayName eq "SCIM Probe Group"'),
            $lookup->getRequestUrl(),
        );
        self::assertSame(
            'PUT',
            $update->getRequestMethod(),
        );
        self::assertSame(
            self::BASE_URL . '/Groups/' . self::GROUP_ID,
            $update->getRequestUrl(),
        );
        self::assertSame(
            self::GROUP_ID,
            $group->remoteId,
        );
    }

    #[DataProvider('unsafeGroupNames')]
    public function testGroupAdoptionScansTheListWhenTheNameNeedsEscaping(string $displayName): void
    {
        // The same escape concern as for users: match the full list instead of the filter
        // expression.
        $conflict = new MockResponse(
            self::errorBody(
                409,
                'Group with this value already exists.',
            ),
            ['http_code' => 409],
        );
        $list = new MockResponse(
            self::json(self::listEnvelope([
                self::groupResource(
                    'group-1',
                    'Unrelated Group',
                ),
                self::groupResource(
                    self::GROUP_ID,
                    $displayName,
                ),
            ], 2)),
            ['http_code' => 200],
        );
        $update = new MockResponse(
            self::json(self::groupResource(self::GROUP_ID, $displayName)),
            ['http_code' => 200],
        );
        $group = $this->client([$conflict, $list, $update])->createGroup(
            new ScimGroup(
                displayName: $displayName,
                externalId: 'committee:probe',
            ),
        );

        self::assertSame(
            self::BASE_URL . '/Groups?startIndex=1',
            $list->getRequestUrl(),
        );
        self::assertSame(
            'PUT',
            $update->getRequestMethod(),
        );
        self::assertSame(
            self::BASE_URL . '/Groups/' . self::GROUP_ID,
            $update->getRequestUrl(),
        );
        self::assertSame(
            self::GROUP_ID,
            $group->remoteId,
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unsafeGroupNames(): iterable
    {
        yield 'a quote' => [
            'Vereeniging "Radix"',
        ];

        yield 'a backslash' => [
            'radix\\group',
        ];

        yield 'a control character' => [
            "group\nname",
        ];
    }

    public function testListGroupsReturnsTheGroupsWithTheirMembers(): void
    {
        $list = new MockResponse(
            self::json(self::listEnvelope([
                self::groupResource(
                    self::GROUP_ID,
                    'SCIM Probe Group',
                    ['member-1'],
                ),
                self::groupResource(
                    '6c1a9f37-2d5b-4a08-9e4f-8b3c5d7a9e12',
                    'Board',
                    [
                        'member-2',
                        'member-3',
                    ],
                ),
            ], 2)),
            ['http_code' => 200],
        );
        $groups = iterator_to_array(
            $this->client([$list])->listGroups(),
            false,
        );

        self::assertCount(
            2,
            $groups,
        );
        self::assertSame(
            self::GROUP_ID,
            $groups[0]->remoteId,
        );
        self::assertSame(
            'SCIM Probe Group',
            $groups[0]->displayName,
        );
        self::assertSame(
            ['member-1'],
            $groups[0]->memberRemoteIds,
        );
        self::assertSame(
            'Board',
            $groups[1]->displayName,
        );
        self::assertSame(
            [
                'member-2',
                'member-3',
            ],
            $groups[1]->memberRemoteIds,
        );
    }

    public function testListUsersPaginatesUntilEveryResourceIsCollected(): void
    {
        $firstPage = new MockResponse(
            self::json(self::listEnvelope([
                self::userResource(
                    'user-1',
                    'm1',
                    '1',
                ),
                self::userResource(
                    'user-2',
                    'm2',
                    '2',
                ),
            ], 3, 2)),
            ['http_code' => 200],
        );
        $secondPage = new MockResponse(
            self::json(self::listEnvelope([
                self::userResource(
                    'user-3',
                    'm3',
                    '3',
                ),
            ], 3, 2)),
            ['http_code' => 200],
        );
        $users = iterator_to_array(
            $this->client([$firstPage, $secondPage])->listUsers(),
            false,
        );

        self::assertCount(
            3,
            $users,
        );
        self::assertSame(
            [
                'user-1',
                'user-2',
                'user-3',
            ],
            array_map(
                static fn (ScimUser $user): string => (string) $user->remoteId,
                $users,
            ),
        );
        // The source derives the page number from startIndex divided by the page size, so the
        // second page of a page size 2 is reached with startIndex 4, not with the index of its
        // first item.
        self::assertStringContainsString(
            'startIndex=1',
            $firstPage->getRequestUrl(),
        );
        self::assertStringContainsString(
            'startIndex=4',
            $secondPage->getRequestUrl(),
        );
        self::assertStringNotContainsString(
            'count=',
            $firstPage->getRequestUrl(),
        );
    }

    public function testTheWalkStopsWhenTotalResultsIsReached(): void
    {
        // A full last page ends the walk on totalResults alone, so no further request goes
        // out.
        $firstPage = new MockResponse(
            self::json(self::listEnvelope([
                self::userResource(
                    'user-1',
                    'm1',
                    '1',
                ),
                self::userResource(
                    'user-2',
                    'm2',
                    '2',
                ),
            ], 4, 2)),
            ['http_code' => 200],
        );
        $secondPage = new MockResponse(
            self::json(self::listEnvelope([
                self::userResource(
                    'user-3',
                    'm3',
                    '3',
                ),
                self::userResource(
                    'user-4',
                    'm4',
                    '4',
                ),
            ], 4, 2)),
            ['http_code' => 200],
        );
        $mock = new MockHttpClient([$firstPage, $secondPage]);
        $client = new AuthentikScimClient(
            $mock,
            new AuthentikEndpoint('https://scim.test'),
            self::TOKEN,
            'test',
            self::BASE_URL,
        );
        $users = iterator_to_array(
            $client->listUsers(),
            false,
        );

        self::assertCount(
            4,
            $users,
        );
        self::assertSame(
            2,
            $mock->getRequestsCount(),
        );
    }

    public function testTheStartIndexAdvancesByTheFallbackPageSize(): void
    {
        // A response without itemsPerPage leaves the page size at twenty, so the second page
        // starts at forty.
        $resources = [];
        for ($i = 0; $i < 20; ++$i) {
            $resources[] = self::userResource(
                'user-' . $i,
                'm' . $i,
                (string) $i,
            );
        }

        $firstPage = new MockResponse(
            self::json(self::listEnvelope($resources)),
            ['http_code' => 200],
        );
        $secondPage = new MockResponse(
            self::json(self::listEnvelope([
                self::userResource(
                    'user-20',
                    'm20',
                    '20',
                ),
            ])),
            ['http_code' => 200],
        );
        $mock = new MockHttpClient([$firstPage, $secondPage]);
        $client = new AuthentikScimClient(
            $mock,
            new AuthentikEndpoint('https://scim.test'),
            self::TOKEN,
            'test',
            self::BASE_URL,
        );
        $users = iterator_to_array(
            $client->listUsers(),
            false,
        );

        self::assertCount(
            21,
            $users,
        );
        self::assertStringContainsString(
            'startIndex=1',
            $firstPage->getRequestUrl(),
        );
        self::assertStringContainsString(
            'startIndex=40',
            $secondPage->getRequestUrl(),
        );
        self::assertStringNotContainsString(
            'count=',
            $firstPage->getRequestUrl(),
        );
        self::assertSame(
            2,
            $mock->getRequestsCount(),
        );
    }

    public function testListingThrowsWhenTheServerRepeatsAFullPage(): void
    {
        // The server keeps returning the first page for every startIndex: a full page that does
        // not advance while totalResults promises more is a truncated list, and a truncated
        // list must fail rather than be read as a shorter one.
        $page = self::json(self::listEnvelope([
            self::userResource(
                'user-1',
                'm1',
                '1',
            ),
            self::userResource(
                'user-2',
                'm2',
                '2',
            ),
        ], 42, 2));
        $client = $this->client([
            new MockResponse(
                $page,
                ['http_code' => 200],
            ),
            new MockResponse(
                $page,
                ['http_code' => 200],
            ),
        ]);

        try {
            iterator_to_array(
                $client->listUsers(),
                false,
            );
            self::fail('expected a ScimException');
        } catch (ScimException $exception) {
            self::assertStringContainsString(
                'the list returned the same page twice after 2 of 42 resources',
                $exception->getMessage(),
            );
        }
    }

    public function testARepeatedPageWithoutTotalResultsEndsTheWalk(): void
    {
        // Without totalResults there is no promise of more resources to truncate: a page that
        // repeats ends the walk with what was collected.
        $page = self::json(self::listEnvelope([
            self::userResource(
                'user-1',
                'm1',
                '1',
            ),
            self::userResource(
                'user-2',
                'm2',
                '2',
            ),
        ], null, 2));
        $users = iterator_to_array(
            $this->client([
                new MockResponse(
                    $page,
                    ['http_code' => 200],
                ),
                new MockResponse(
                    $page,
                    ['http_code' => 200],
                ),
            ])->listUsers(),
            false,
        );

        self::assertCount(
            2,
            $users,
        );
    }

    public function testListingStopsOnAShortPage(): void
    {
        // A page shorter than the page size is the last one, whatever the server says or omits.
        $list = new MockResponse(
            self::json(self::listEnvelope([
                self::userResource(
                    'user-1',
                    'm1',
                    '1',
                ),
            ], 20, 20)),
            ['http_code' => 200],
        );
        $mock = new MockHttpClient([$list]);
        $client = new AuthentikScimClient(
            $mock,
            new AuthentikEndpoint('https://scim.test'),
            self::TOKEN,
            'test',
            self::BASE_URL,
        );
        $users = iterator_to_array(
            $client->listUsers(),
            false,
        );

        self::assertCount(
            1,
            $users,
        );
        self::assertSame(
            1,
            $mock->getRequestsCount(),
        );
    }

    public function testListingFailsAtThePageCap(): void
    {
        // A source that keeps returning full pages of fresh ids would run the walk forever and
        // hang the consumer and the nightly list scans, so the walk ends in an error at the
        // cap instead.
        $mock = new MockHttpClient(static function (string $method, string $url): ResponseInterface {
            parse_str(
                (string) parse_url(
                    $url,
                    PHP_URL_QUERY,
                ),
                $query,
            );
            $start = (int) ($query['startIndex'] ?? 1);
            $resources = [];
            for ($i = 0; $i < 20; ++$i) {
                $resources[] = self::userResource(
                    'user-' . $start . '-' . $i,
                    'm' . $start . $i,
                    (string) ($start + $i),
                );
            }

            return new MockResponse(
                self::json(self::listEnvelope($resources, null, 20)),
                ['http_code' => 200],
            );
        });
        $client = new AuthentikScimClient(
            $mock,
            new AuthentikEndpoint('https://scim.test'),
            self::TOKEN,
            'test',
            self::BASE_URL,
        );

        try {
            // The walk is consumed without collecting: the cap throws long before the end, and
            // keeping every user of the ten thousand pages would spend memory the suite cannot.
            $seen = 0;
            foreach ($client->listUsers() as $user) {
                ++$seen;
            }

            self::fail('expected a ScimException');
        } catch (ScimException $exception) {
            self::assertStringContainsString(
                'the list returned 10000 full pages without advancing',
                $exception->getMessage(),
            );
        }
    }

    public function testMalformedListBodiesAreTolerated(): void
    {
        $brokenKey = new MockResponse(
            self::json(['Resources' => 'not a list']),
            ['http_code' => 200],
        );
        self::assertSame(
            [],
            iterator_to_array(
                $this->client([$brokenKey])->listUsers(),
                false,
            ),
        );

        $garbageEntry = new MockResponse(
            self::json([
                'Resources' => [
                    self::userResource(
                        'user-1',
                        'm1',
                        '1',
                    ),
                    'garbage',
                ],
            ]),
            ['http_code' => 200],
        );
        $users = iterator_to_array(
            $this->client([$garbageEntry])->listUsers(),
            false,
        );

        self::assertCount(
            1,
            $users,
        );
        self::assertSame(
            'user-1',
            $users[0]->remoteId,
        );
    }

    public function testAnEmptySuccessBodyEndsTheWalk(): void
    {
        $empty = new MockResponse(
            '',
            ['http_code' => 200],
        );

        self::assertSame(
            [],
            iterator_to_array(
                $this->client([$empty])->listUsers(),
                false,
            ),
        );
    }

    #[DataProvider('nonJsonSuccessBodies')]
    public function testNonJsonSuccessBodiesAreNotRetryable(
        string $body,
        string $detail,
    ): void {
        $response = new MockResponse(
            $body,
            ['http_code' => 200],
        );

        try {
            iterator_to_array(
                $this->client([$response])->listUsers(),
                false,
            );
            self::fail('The success status must surface as ScimException.');
        } catch (ScimException $exception) {
            self::assertSame(
                200,
                $exception->status,
            );
            self::assertFalse($exception->retryable);
            self::assertSame(
                $detail,
                $exception->detail,
            );
        }
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function nonJsonSuccessBodies(): iterable
    {
        yield 'html' => [
            '<html><body>not JSON</body></html>',
            'the response body is not JSON',
        ];

        yield 'a JSON scalar' => [
            '"a string"',
            'the response body is not a JSON object',
        ];
    }

    public function testAnErrorDetailIsTruncated(): void
    {
        $response = new MockResponse(
            self::errorBody(
                500,
                str_repeat(
                    'a',
                    600,
                ),
            ),
            ['http_code' => 500],
        );

        try {
            iterator_to_array(
                $this->client([$response])->listUsers(),
                false,
            );
            self::fail('expected a ScimException');
        } catch (ScimException $exception) {
            self::assertNotNull($exception->detail);
            self::assertSame(
                500,
                strlen($exception->detail),
            );
        }
    }

    public function testACreateUserWithoutAnIdFails(): void
    {
        $response = new MockResponse(
            self::json(self::withoutId(self::userResource('user-1', 'm1', '1'))),
            ['http_code' => 201],
        );

        try {
            $this->client([$response])->createUser(self::probeUser());
            self::fail('expected a ScimException');
        } catch (ScimException $exception) {
            self::assertFalse($exception->retryable);
            self::assertStringContainsString(
                'the create response carries no id',
                $exception->getMessage(),
            );
        }
    }

    public function testACreateGroupWithoutAnIdFails(): void
    {
        $response = new MockResponse(
            self::json(self::withoutId(self::groupResource(self::GROUP_ID, 'SCIM Probe Group'))),
            ['http_code' => 201],
        );

        try {
            $this->client([$response])->createGroup(self::probeGroup());
            self::fail('expected a ScimException');
        } catch (ScimException $exception) {
            self::assertFalse($exception->retryable);
            self::assertStringContainsString(
                'the create response carries no id',
                $exception->getMessage(),
            );
        }
    }

    public function testATransportFailureIsRetryableAndKeepsTheCause(): void
    {
        $failed = new MockResponse(
            '',
            ['error' => 'Connection refused'],
        );
        try {
            $this->client([$failed])->createUser(self::probeUser());
            self::fail('A transport failure must surface as ScimException.');
        } catch (ScimException $exception) {
            self::assertNull($exception->status);
            self::assertTrue($exception->retryable);
            self::assertStringContainsString(
                'Connection refused',
                $exception->getMessage(),
            );
            self::assertStringNotContainsString(
                self::TOKEN,
                $exception->getMessage(),
            );
        }
    }

    public function testAServerCrashWithAnHtmlBodyIsNotRetryable(): void
    {
        // An HTML body is the source crashing on the request, and the same request returns the
        // same crash, so it must not be retried.
        $crash = new MockResponse(
            '<html><head><title>authentik</title></head><body>Server Error (500)</body></html>',
            ['http_code' => 500],
        );
        try {
            $this->client([$crash])->createUser(self::probeUser());
            self::fail('The crash must surface as ScimException.');
        } catch (ScimException $exception) {
            self::assertSame(
                500,
                $exception->status,
            );
            self::assertFalse($exception->retryable);
            self::assertNull($exception->detail);
            self::assertStringNotContainsString(
                self::TOKEN,
                $exception->getMessage(),
            );
            self::assertStringNotContainsString(
                '<html',
                $exception->getMessage(),
            );
        }
    }

    public function testA500WithAScimErrorBodyIsRetryable(): void
    {
        $broken = new MockResponse(
            self::errorBody(
                500,
                'Something broke.',
            ),
            ['http_code' => 500],
        );
        try {
            $this->client([$broken])->updateUser(
                self::USER_ID,
                self::probeUser(),
            );
            self::fail('The 500 must surface as ScimException.');
        } catch (ScimException $exception) {
            self::assertSame(
                500,
                $exception->status,
            );
            self::assertTrue($exception->retryable);
            self::assertSame(
                'Something broke.',
                $exception->detail,
            );
        }
    }

    #[DataProvider('availabilityStatuses')]
    public function testAnAvailabilityStatusIsRetryableWhateverTheBody(int $status): void
    {
        // The availability statuses stay retryable whatever the body: the source restarting or
        // the proxy in front of it hiccupping is transient, and the body does not change that.
        $unavailable = new MockResponse(
            '<html><body>Service Unavailable</body></html>',
            ['http_code' => $status],
        );
        try {
            $this->client([$unavailable])->createUser(self::probeUser());
            self::fail('The availability status must surface as ScimException.');
        } catch (ScimException $exception) {
            self::assertSame(
                $status,
                $exception->status,
            );
            self::assertTrue($exception->retryable);
        }
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function availabilityStatuses(): iterable
    {
        yield 'bad gateway' => [
            502,
        ];

        yield 'unavailable' => [
            503,
        ];

        yield 'gateway timeout' => [
            504,
        ];
    }

    #[DataProvider('other4xxStatuses')]
    public function testOther4xxStatusesKeepTheDetailAndAreNotRetryable(int $status): void
    {
        $refused = new MockResponse(
            self::errorBody(
                $status,
                'Invalid token',
            ),
            ['http_code' => $status],
        );
        try {
            $this->client([$refused])->updateUser(
                self::USER_ID,
                self::probeUser(),
            );
            self::fail('The 4xx must surface as ScimException.');
        } catch (ScimException $exception) {
            self::assertSame(
                $status,
                $exception->status,
            );
            self::assertFalse($exception->retryable);
            self::assertSame(
                'Invalid token',
                $exception->detail,
            );
            self::assertStringContainsString(
                'Invalid token',
                $exception->getMessage(),
            );
            self::assertStringNotContainsString(
                self::TOKEN,
                $exception->getMessage(),
            );
        }
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function other4xxStatuses(): iterable
    {
        yield 'bad request' => [
            400,
        ];

        yield 'unauthorized' => [
            401,
        ];

        yield 'forbidden' => [
            403,
        ];
    }

    #[DataProvider('retryAfterVariants')]
    public function testRateLimitingIsRetryableWithTheParsedRetryAfter(
        ?string $retryAfter,
        ?int $expectedMs,
    ): void {
        $info = ['http_code' => 429];
        if (null !== $retryAfter) {
            $info['response_headers'] = ['Retry-After' => $retryAfter];
        }

        $rateLimited = new MockResponse(
            self::errorBody(
                429,
                'Slow down',
            ),
            $info,
        );

        try {
            $this->client([$rateLimited])->updateUser(
                self::USER_ID,
                self::probeUser(),
            );
            self::fail('The 429 must surface as ScimException.');
        } catch (ScimException $exception) {
            self::assertSame(
                429,
                $exception->status,
            );
            self::assertTrue($exception->retryable);
            self::assertSame(
                $expectedMs,
                $exception->retryAfterMs,
            );
        }
    }

    /**
     * @return iterable<string, array{string|null, int|null}>
     */
    public static function retryAfterVariants(): iterable
    {
        yield 'seconds' => [
            '30',
            30_000,
        ];

        // A date in the past clamps to zero rather than a negative wait. The date is derived
        // from the clock, so the variant stays a date in the past whenever the suite runs.
        yield 'a date in the past' => [
            new DateTimeImmutable(
                '-1 day',
                new DateTimeZone('UTC'),
            )->format(
                DateTimeImmutable::RFC2822,
            ),
            0,
        ];

        yield 'no header' => [
            null,
            null,
        ];
    }

    public function testItRefusesAnEmptyEndpoint(): void
    {
        try {
            new AuthentikScimClient(
                new MockHttpClient([]),
                new AuthentikEndpoint(''),
                self::TOKEN,
                'test',
            );
            self::fail('expected a LogicException');
        } catch (LogicException $exception) {
            self::assertStringContainsString(
                'AUTHENTIK_INTERNAL_URL is empty',
                $exception->getMessage(),
            );
        }
    }

    public function testItRefusesAnEndpointWithEmbeddedCredentials(): void
    {
        try {
            new AuthentikScimClient(
                new MockHttpClient([]),
                new AuthentikEndpoint('https://user:pass@example.com'),
                self::TOKEN,
                'test',
            );
            self::fail('expected a LogicException');
        } catch (LogicException $exception) {
            self::assertStringContainsString(
                'not a usable endpoint',
                $exception->getMessage(),
            );
        }
    }

    #[DataProvider('unusableEndpoints')]
    public function testItRefusesAnUnusableEndpoint(string $baseUrl): void
    {
        try {
            new AuthentikScimClient(
                new MockHttpClient([]),
                new AuthentikEndpoint($baseUrl),
                self::TOKEN,
                'test',
            );
            self::fail('expected a LogicException');
        } catch (LogicException $exception) {
            self::assertStringContainsString(
                'not a usable endpoint',
                $exception->getMessage(),
            );
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unusableEndpoints(): iterable
    {
        yield 'a scheme outside http and https' => [
            'ftp://scim.test/v2',
        ];

        yield 'no scheme' => [
            'scim.test/v2',
        ];
    }

    public function testItAcceptsTheComposeServiceNameInDevelopment(): void
    {
        $endpoint = new AuthentikEndpoint('http://authentik:9000');

        $endpoint->assertSafe('dev');

        self::assertSame(
            'http://authentik:9000/source/scim/radix/v2',
            $endpoint->scimBaseUrl(),
        );
    }

    public function testItRefusesAPlainHttpEndpointOutsideTheDevelopmentStack(): void
    {
        try {
            new AuthentikScimClient(
                new MockHttpClient([]),
                new AuthentikEndpoint('http://example.com'),
                self::TOKEN,
                'dev',
            );
            self::fail('expected a LogicException');
        } catch (LogicException $exception) {
            self::assertStringContainsString(
                'plain http for a host outside the development stack',
                $exception->getMessage(),
            );
        }
    }

    public function testItAcceptsTheDevelopmentAndHttpsEndpointsWhenEnabled(): void
    {
        // The accepted endpoints, each proved by a request that receives a response: the
        // construction alone would not show the endpoint is usable.
        $created = new MockResponse(
            self::json(self::userResource(self::USER_ID)),
            ['http_code' => 201],
        );
        $client = new AuthentikScimClient(
            new MockHttpClient([$created]),
            new AuthentikEndpoint('https://id.gewis.net'),
            self::TOKEN,
            'test',
        );

        self::assertSame(
            self::USER_ID,
            $client->createUser(self::probeUser())->remoteId,
        );
    }

    /**
     * The token check runs before the base-URL checks: an enabled sync with an empty token
     * fails at the token, whatever the URL contains.
     */
    public function testItRefusesAnEmptyTokenWhenEnabled(): void
    {
        try {
            new AuthentikScimClient(
                new MockHttpClient([]),
                new AuthentikEndpoint('https://scim.test'),
                '',
                'test',
            );
            self::fail('expected a LogicException');
        } catch (LogicException $exception) {
            self::assertStringContainsString(
                'SCIM_AUTHENTIK_TOKEN is empty',
                $exception->getMessage(),
            );
        }
    }

    /**
     * @param list<MockResponse> $responses
     */
    private function client(array $responses): AuthentikScimClient
    {
        return new AuthentikScimClient(
            new MockHttpClient($responses),
            new AuthentikEndpoint('https://scim.test'),
            self::TOKEN,
            'test',
            self::BASE_URL,
        );
    }

    private static function probeUser(): ScimUser
    {
        return new ScimUser(
            userName: 'm90001',
            externalId: '90001',
            givenName: 'SCIM',
            familyName: 'Probe',
            formattedName: 'SCIM Probe',
            emails: [
                new ScimEmail(
                    value: 'm90001@example.org',
                    primary: true,
                    type: 'work',
                ),
            ],
        );
    }

    private static function probeGroup(): ScimGroup
    {
        return new ScimGroup(
            displayName: 'SCIM Probe Group',
            externalId: 'committee:probe',
        );
    }

    /**
     * A user resource in the shape the source returns it.
     *
     * @return array<string, mixed>
     */
    private static function userResource(
        string $id,
        string $userName = 'm90001',
        string $externalId = '90001',
    ): array {
        return [
            'schemas' => [ScimUser::SCHEMA],
            'id' => $id,
            'userName' => $userName,
            'externalId' => $externalId,
            'name' => [
                'formatted' => $userName,
                'givenName' => 'SCIM',
                'familyName' => 'Probe',
            ],
            'displayName' => $userName,
            'active' => true,
            'emails' => [
                [
                    'value' => $userName . '@example.org',
                    'type' => 'work',
                    'primary' => true,
                ],
            ],
            'meta' => [
                'resourceType' => 'User',
                'location' => self::BASE_URL . '/Users/' . $id,
            ],
        ];
    }

    /**
     * A group resource in the shape the source returns it.
     *
     * @param list<string> $memberRemoteIds
     *
     * @return array<string, mixed>
     */
    private static function groupResource(
        string $id,
        string $displayName = 'SCIM Probe Group',
        array $memberRemoteIds = [],
        ?string $externalId = 'committee:probe',
    ): array {
        $resource = [
            'schemas' => [ScimGroup::SCHEMA],
            'id' => $id,
            'displayName' => $displayName,
            'members' => ScimGroup::memberObjects($memberRemoteIds),
            'meta' => [
                'resourceType' => 'Group',
                'location' => self::BASE_URL . '/Groups/' . $id,
            ],
        ];
        if (null !== $externalId) {
            $resource['externalId'] = $externalId;
        }

        return $resource;
    }

    /**
     * A SCIM ListResponse envelope.
     *
     * @param list<array<string, mixed>> $resources
     *
     * @return array<string, mixed>
     */
    private static function listEnvelope(
        array $resources,
        ?int $totalResults = null,
        ?int $itemsPerPage = null,
    ): array {
        $envelope = [];
        if (null !== $totalResults) {
            $envelope['totalResults'] = $totalResults;
        }

        if (null !== $itemsPerPage) {
            $envelope['itemsPerPage'] = $itemsPerPage;
        }

        $envelope['schemas'] = ['urn:ietf:params:scim:api:messages:2.0:ListResponse'];
        $envelope['Resources'] = $resources;

        return $envelope;
    }

    /**
     * A SCIM error response.
     */
    private static function errorBody(
        int $status,
        string $detail,
    ): string {
        return self::json([
            'schemas' => ['urn:ietf:params:scim:api:messages:2.0:Error'],
            'detail' => $detail,
            'status' => $status,
        ]);
    }

    /**
     * @param array<string, mixed> $resource
     *
     * @return array<string, mixed>
     */
    private static function withoutId(array $resource): array
    {
        unset($resource['id']);

        return $resource;
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function json(array $data): string
    {
        return (string) json_encode($data);
    }
}
