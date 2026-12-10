<?php

declare(strict_types=1);

namespace App\Tests\Integration\Scim;

use App\Entity\Association\Member;
use App\Service\Scim\AuthentikScimClient;
use App\Service\Scim\ScimGroup;
use App\Service\Scim\ScimUser;
use App\Tests\Integration\DatabaseTestCase;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bridge\PhpUnit\Attribute\DnsSensitive;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;

use function in_array;
use function json_decode;
use function parse_url;
use function sprintf;

use const PHP_URL_HOST;
use const PHP_URL_PORT;
use const PHP_URL_SCHEME;

/**
 * Base class for the tests that talk to a real SCIM source: the dedicated test source of the
 * Authentik instance (`radix-test`), named by SCIM_AUTHENTIK_TEST_BASE_URL and
 * SCIM_AUTHENTIK_TEST_TOKEN. An ordinary local run passes both from `.env.local`, and the CI job
 * that starts Authentik passes its own; where they are unset the tests skip, because an ordinary
 * CI run has no source to talk to. The host allowlist is the defence in depth on top of that:
 * these tests delete what they create, and the source performs hard deletes, so the group must
 * never point at anything but a throwaway development source.
 */
#[Group('authentik')]
#[DnsSensitive]
abstract class AuthentikIntegrationTestCase extends DatabaseTestCase
{
    /**
     * The loopback of a host-side run and the service name of the development stack, where the
     * source only ever holds test data.
     */
    private const array ALLOWED_HOSTS = [
        'localhost',
        '127.0.0.1',
        'authentik',
    ];

    protected AuthentikScimClient $client;

    protected HttpClientInterface $httpClient;

    protected string $adminToken = '';

    /**
     * The API root (…/api/v3), derived from the source's base URL.
     */
    protected string $apiRoot = '';

    /**
     * The remote objects this test created, so the teardown can take them away even when an
     * assertion in the middle of the test failed. The shared source holds test data only, but a
     * leak would still change the state the next test starts from.
     *
     * @var list<string>
     */
    protected array $createdUserIds = [];

    /** @var list<string> */
    protected array $createdGroupIds = [];

    protected function setUp(): void
    {
        parent::setUp();

        $baseUrl = (string) ($_SERVER['SCIM_AUTHENTIK_TEST_BASE_URL'] ?? '');
        $token = (string) ($_SERVER['SCIM_AUTHENTIK_TEST_TOKEN'] ?? '');

        if (
            '' === $baseUrl
            || '' === $token
        ) {
            self::markTestSkipped(
                'SCIM_AUTHENTIK_TEST_BASE_URL and SCIM_AUTHENTIK_TEST_TOKEN name the dedicated test source; '
                . 'without them there is no source to run against.',
            );
        }

        $host = (string) parse_url(
            $baseUrl,
            PHP_URL_HOST,
        );
        if (
            !in_array(
                $host,
                self::ALLOWED_HOSTS,
                true,
            )
        ) {
            self::fail(sprintf(
                'Refusing to run the SCIM integration tests against "%s": the group may only point at a '
                . 'throwaway development source (localhost or the compose service name authentik), because it '
                . 'deletes what it creates.',
                $host,
            ));
        }

        $this->adminToken = (string) ($_SERVER['SCIM_AUTHENTIK_ADMIN_TOKEN'] ?? '');

        $scheme = (string) parse_url(
            $baseUrl,
            PHP_URL_SCHEME,
        );
        $port = parse_url(
            $baseUrl,
            PHP_URL_PORT,
        );
        if (null === $port) {
            // The URL names no port: https takes 443 and plain http 80, the scheme's own default.
            $port = 'https' === $scheme
                ? 443
                : 80;
        }

        $this->apiRoot = sprintf(
            '%s://%s:%s/api/v3',
            $scheme,
            $host,
            (string) $port,
        );

        $this->httpClient = HttpClient::create();
        $this->client = new AuthentikScimClient(
            $this->httpClient,
            $baseUrl,
            $token,
            true,
        );
    }

    protected function tearDown(): void
    {
        // The cleanup runs here rather than at the end of each test: a failing assertion in the
        // middle of a test must not leak its objects into the shared source. The deletes are
        // idempotent, so objects the test already took away — the clear command's test deletes
        // everything the sync owns — stay no-ops.
        if (isset($this->client)) {
            foreach ($this->createdGroupIds as $remoteId) {
                $this->client->deleteGroup($remoteId);
            }

            foreach ($this->createdUserIds as $remoteId) {
                $this->client->deleteUser($remoteId);
            }
        }

        parent::tearDown();
    }

    protected function rememberUser(
        ScimUser $user,
    ): ScimUser {
        if (null !== $user->remoteId) {
            $this->createdUserIds[] = $user->remoteId;
        }

        return $user;
    }

    protected function rememberGroup(
        ScimGroup $group,
    ): ScimGroup {
        if (null !== $group->remoteId) {
            $this->createdGroupIds[] = $group->remoteId;
        }

        return $group;
    }

    /**
     * The user with the given external identifier, or null. The list returns every field the
     * client maps for a user, and walking it also exercises the pinned source's pagination.
     */
    protected function findUserByExternalId(
        string $externalId,
    ): ?ScimUser {
        foreach ($this->client->listUsers() as $user) {
            if ($externalId === $user->externalId) {
                return $user;
            }
        }

        return null;
    }

    /**
     * The group with the given external identifier, or null. Same list walk as for users.
     */
    protected function findGroupByExternalId(
        string $externalId,
    ): ?ScimGroup {
        foreach ($this->client->listGroups() as $group) {
            if ($externalId === $group->externalId) {
                return $group;
            }
        }

        return null;
    }

    /**
     * One call to the admin API with the admin credential: the SCIM endpoint returns only what the
     * source manages, so the safety baseline reads the state the SCIM endpoint cannot show.
     *
     * @return array<string, mixed>
     */
    protected function adminApi(
        string $path,
        string $method = 'GET',
    ): array {
        $response = $this->httpClient->request(
            $method,
            $this->apiRoot . $path,
            ['auth_bearer' => $this->adminToken],
        );
        self::assertSame(
            200,
            $response->getStatusCode(),
            sprintf(
                '%s %s should answer 200, got %s: %s',
                $method,
                $path,
                $response->getStatusCode(),
                $response->getContent(false),
            ),
        );

        /** @var array<string, mixed> $data */
        $data = json_decode(
            $response->getContent(false),
            true,
        );
        self::assertIsArray($data);

        return $data;
    }

    /**
     * Hides a member in the projection, the way the register does when a member is locked out.
     * The write goes through the ORM, as every projection write does, so the second-level cache
     * stays level with the row.
     */
    protected function hideMember(
        int $lidnr,
    ): void {
        $member = $this->entityManager->find(
            Member::class,
            $lidnr,
        );
        self::assertNotNull(
            $member,
            'The seed must hold the member to hide.',
        );
        $member->hidden = true;
        $this->entityManager->flush();
    }
}
