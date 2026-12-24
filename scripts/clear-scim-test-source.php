#!/usr/bin/env php
<?php

declare(strict_types=1);

/*
 * Clears the users and groups from the development Authentik's dedicated `radix-test` SCIM
 * source. The integration tests run against that source and clean up what they create; a
 * failed or interrupted run can leave objects behind, so `make test-prepare` resets the source
 * the same way it resets the test databases. The source only lists objects provisioned through
 * it, so every listed object belongs to a test run.
 */

use App\Service\Scim\AuthentikEndpoint;
use App\Service\Scim\AuthentikScimClient;
use Symfony\Component\HttpClient\HttpClient;

require dirname(__DIR__) . '/vendor/autoload.php';

$internalUrl = getenv('AUTHENTIK_INTERNAL_URL');
if (
    !is_string($internalUrl)
    || '' === $internalUrl
) {
    fwrite(
        STDERR,
        "AUTHENTIK_INTERNAL_URL is not set.\n",
    );
    exit(1);
}

$token = getenv('SCIM_AUTHENTIK_TEST_TOKEN');
if (
    !is_string($token)
    || '' === $token
) {
    fwrite(
        STDERR,
        "SCIM_AUTHENTIK_TEST_TOKEN is not set.\n",
    );
    exit(1);
}

$environment = getenv('APP_ENV');
$environment = is_string($environment)
    ? $environment
    : '';

$endpoint = new AuthentikEndpoint($internalUrl);
if (
    !in_array(
        $environment,
        [
            'dev',
            'test',
        ],
        true,
    )
    || !$endpoint->isAllowedDevelopmentHost()
) {
    fwrite(
        STDERR,
        "The SCIM test source is only cleared on a development or test host.\n",
    );
    exit(1);
}

$client = new AuthentikScimClient(
    HttpClient::create(),
    $endpoint,
    $token,
    $environment,
    $endpoint->baseUrl() . '/source/scim/radix-test/v2',
);

$userIds = [];
foreach ($client->listUsers() as $user) {
    if (null === $user->remoteId) {
        continue;
    }

    $userIds[] = $user->remoteId;
}

$groupIds = [];
foreach ($client->listGroups() as $group) {
    if (null === $group->remoteId) {
        continue;
    }

    $groupIds[] = $group->remoteId;
}

foreach ($userIds as $remoteId) {
    $client->deleteUser($remoteId);
}

foreach ($groupIds as $remoteId) {
    $client->deleteGroup($remoteId);
}

echo sprintf(
    "Cleared %d users and %d groups from the SCIM test source.\n",
    count($userIds),
    count($groupIds),
);
