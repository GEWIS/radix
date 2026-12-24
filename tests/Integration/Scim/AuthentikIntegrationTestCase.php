<?php

declare(strict_types=1);

namespace App\Tests\Integration\Scim;

use App\Entity\Association\Member;
use App\Service\Scim\AuthentikEndpoint;
use App\Service\Scim\AuthentikScimClient;
use App\Service\Scim\ScimGroup;
use App\Service\Scim\ScimUser;
use App\Tests\Integration\DatabaseTestCase;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bridge\PhpUnit\Attribute\DnsSensitive;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;

use function bin2hex;
use function fclose;
use function flock;
use function fopen;
use function getenv;
use function in_array;
use function is_resource;
use function is_string;
use function parse_url;
use function random_bytes;
use function rtrim;
use function sprintf;
use function sys_get_temp_dir;

use const LOCK_EX;
use const LOCK_UN;
use const PHP_URL_HOST;
use const PHP_URL_PORT;
use const PHP_URL_SCHEME;

/**
 * Base class for the SCIM integration tests. `SCIM_TEST_BASE_URL` and `SCIM_TEST_TOKEN` name
 * the lightweight test server CI runs against; without them the dedicated
 * `radix-test` source of the development Authentik is used when `SCIM_AUTHENTIK_TEST_TOKEN` is
 * set, which `make test` passes. Every test verifies its result through SCIM reads, so the same
 * suite runs against both sources.
 */
#[Group('authentik')]
#[Group('scim')]
#[DnsSensitive]
abstract class AuthentikIntegrationTestCase extends DatabaseTestCase
{
    /**
     * Only throwaway development and test sources may be used: these tests delete what they
     * create, and the source performs hard deletes.
     */
    private const array ALLOWED_HOSTS = [
        'localhost',
        '127.0.0.1',
        'host.docker.internal',
        'authentik',
    ];

    protected AuthentikScimClient $client;

    protected AuthentikEndpoint $endpoint;

    protected HttpClientInterface $httpClient;

    /** @var resource|null */
    private mixed $sourceLock = null;

    /** @var list<string> */
    protected array $createdUserIds = [];

    /** @var list<string> */
    protected array $createdGroupIds = [];

    protected function setUp(): void
    {
        parent::setUp();

        $baseUrl = self::environment('SCIM_TEST_BASE_URL');
        $token = self::environment('SCIM_TEST_TOKEN');

        if ('' === $baseUrl) {
            $internalUrl = rtrim(
                self::environment('AUTHENTIK_INTERNAL_URL'),
                '/',
            );
            $token = self::environment('SCIM_AUTHENTIK_TEST_TOKEN');
            if (
                '' !== $internalUrl
                && '' !== $token
            ) {
                $baseUrl = $internalUrl . '/source/scim/radix-test/v2';
            }
        }

        if (
            '' === $baseUrl
            || '' === $token
        ) {
            self::markTestSkipped(
                'SCIM_TEST_BASE_URL and SCIM_TEST_TOKEN (or AUTHENTIK_INTERNAL_URL and '
                . 'SCIM_AUTHENTIK_TEST_TOKEN) name a test source; without them there is nothing to run against.',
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
                'Refusing to run the SCIM integration tests against "%s": only a throwaway local or test '
                . 'source may be used, because the tests delete what they create.',
                $host,
            ));
        }

        $scheme = (string) parse_url(
            $baseUrl,
            PHP_URL_SCHEME,
        );
        $port = parse_url(
            $baseUrl,
            PHP_URL_PORT,
        );
        $root = sprintf(
            '%s://%s%s',
            $scheme,
            $host,
            null !== $port ? ':' . $port : '',
        );

        $handle = fopen(
            sys_get_temp_dir() . '/radix-scim-test-source.lock',
            'c',
        );
        if (false === $handle) {
            self::fail('Could not open the SCIM test source lock.');
        }

        $this->sourceLock = $handle;
        flock(
            $this->sourceLock,
            LOCK_EX,
        );

        $this->endpoint = new AuthentikEndpoint($root);
        $this->httpClient = HttpClient::create();
        $this->client = new AuthentikScimClient(
            $this->httpClient,
            $this->endpoint,
            $token,
            'test',
            $baseUrl,
        );
    }

    protected function tearDown(): void
    {
        if (isset($this->client)) {
            foreach ($this->createdGroupIds as $remoteId) {
                $this->client->deleteGroup($remoteId);
            }

            foreach ($this->createdUserIds as $remoteId) {
                $this->client->deleteUser($remoteId);
            }
        }

        if (is_resource($this->sourceLock)) {
            flock(
                $this->sourceLock,
                LOCK_UN,
            );
            fclose($this->sourceLock);
            $this->sourceLock = null;
        }

        parent::tearDown();
    }

    protected function rememberUser(ScimUser $user): ScimUser
    {
        if (null !== $user->remoteId) {
            $this->createdUserIds[] = $user->remoteId;
        }

        return $user;
    }

    protected function rememberGroup(ScimGroup $group): ScimGroup
    {
        if (null !== $group->remoteId) {
            $this->createdGroupIds[] = $group->remoteId;
        }

        return $group;
    }

    protected function findUserByExternalId(string $externalId): ?ScimUser
    {
        foreach ($this->client->listUsers() as $user) {
            if ($externalId === $user->externalId) {
                return $user;
            }
        }

        return null;
    }

    protected function findGroupByExternalId(string $externalId): ?ScimGroup
    {
        foreach ($this->client->listGroups() as $group) {
            if ($externalId === $group->externalId) {
                return $group;
            }
        }

        return null;
    }

    protected function uniqueName(string $prefix): string
    {
        return sprintf(
            '%s %s',
            $prefix,
            bin2hex(random_bytes(4)),
        );
    }

    protected function uniqueUserName(string $prefix = 'lifecycle-'): string
    {
        return $prefix . bin2hex(random_bytes(6));
    }

    /**
     * Hides a member in the projection, as the register does when a member is locked out.
     */
    protected function hideMember(int $lidnr): void
    {
        $member = $this->entityManager->find(
            Member::class,
            $lidnr,
        );
        self::assertNotNull(
            $member,
            'The seed must contain the member to hide.',
        );
        $member->hidden = true;
        $this->entityManager->flush();
    }

    private static function environment(string $name): string
    {
        $value = $_SERVER[$name] ?? $_ENV[$name] ?? getenv($name);

        return is_string($value)
            ? $value
            : '';
    }
}
