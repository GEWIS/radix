#!/usr/bin/env php
<?php

declare(strict_types=1);

/*
 * Clones the prepared test databases for each ParaTest worker.
 *
 * The `when@test` Doctrine configuration puts the databases at `_test<TEST_TOKEN>`; ParaTest assigns each worker a
 * token (1, 2, ...) and the suite expects the matching database to exist. Replaying the migrations and the fixtures
 * per worker would cost seconds each; copying the prepared `_test` databases through PostgreSQL's template mechanism
 * does not. Existing copies are reused until `test-prepare` changes the prepared databases.
 */

$projectDir = dirname(
    __DIR__,
);

require $projectDir . '/vendor/autoload.php';

/**
 * Quotes an identifier for PostgreSQL, which doubles embedded quotes.
 */
function identifier(string $name): string
{
    return '"' . str_replace(
        '"',
        '""',
        $name,
    ) . '"';
}

/**
 * Removes a directory recursively, so a worker starts with an empty filesystem cache.
 */
function removeDirectory(string $directory): void
{
    if (!is_dir($directory)) {
        return;
    }

    $entries = scandir($directory);
    if (false === $entries) {
        return;
    }

    foreach ($entries as $entry) {
        if (
            '.' === $entry
            || '..' === $entry
        ) {
            continue;
        }

        $path = $directory . '/' . $entry;
        if (is_dir($path) && !is_link($path)) {
            removeDirectory($path);
        } else {
            unlink($path);
        }
    }

    rmdir($directory);
}

/**
 * @return array{0: PDO, 1: string} the connection to the maintenance database and the database name it was built for
 */
function connect(
    string $dsn,
): array {
    $url = parse_url($dsn);
    if (false === $url || !is_array($url)) {
        throw new RuntimeException('Could not parse a database DSN.');
    }

    $database = ltrim(
        (string) ($url['path'] ?? ''),
        '/',
    );
    if ('' === $database) {
        throw new RuntimeException('A database DSN names no database.');
    }

    $query = [];
    parse_str(
        (string) ($url['query'] ?? ''),
        $query,
    );
    $sslmode = is_string($query['sslmode'] ?? null)
        ? ';sslmode=' . $query['sslmode']
        : '';

    $pdo = new PDO(
        sprintf(
            'pgsql:host=%s;port=%d;dbname=postgres%s',
            (string) ($url['host'] ?? '127.0.0.1'),
            (int) ($url['port'] ?? 5432),
            $sslmode,
        ),
        urldecode((string) ($url['user'] ?? '')),
        urldecode((string) ($url['pass'] ?? '')),
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ],
    );

    return [$pdo, $database];
}

$count = (int) ($argv[1] ?? 4);
if ($count < 1) {
    fwrite(
        STDERR,
        "Usage: scripts/test-databases.php <workers>\n",
    );

    exit(2);
}

$dsns = [];
$fileValues = null;
foreach (
    [
        'DATABASE_DSN',
        'APPLICATION_DSN',
    ] as $variable
) {
    $value = getenv($variable);
    if (false === $value || '' === $value) {
        $fileValues ??= new Symfony\Component\Dotenv\Dotenv()->parse(
            (string) file_get_contents($projectDir . '/.env.test'),
            $projectDir . '/.env.test',
        );
        $value = is_string($fileValues[$variable] ?? null)
            ? $fileValues[$variable]
            : null;
    }

    if (null === $value || '' === $value) {
        throw new RuntimeException(sprintf('%s is not set.', $variable));
    }

    $dsns[] = $value;
}

$marker = $projectDir . '/var/cache/test/parallel-databases';
$reuse = is_file($marker);

foreach ($dsns as $dsn) {
    [
        $pdo, $database
    ] = connect($dsn);

    $prepared = $database . '_test';
    $exists = $pdo->prepare('SELECT 1 FROM pg_database WHERE datname = :name');
    $exists->execute(['name' => $prepared]);
    if (false === $exists->fetchColumn()) {
        throw new RuntimeException(sprintf(
            'The prepared test database %s does not exist; run `make test-prepare` first.',
            $prepared,
        ));
    }

    // A template cannot be copied while a session is connected to it. Only the base database is touched; workers
    // connect to the token-named copies.
    $terminate = $pdo->prepare('SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE datname = :name AND pid <> pg_backend_pid()');
    $terminate->execute(['name' => $prepared]);

    if (!$reuse) {
        // Worker counts can change between runs, so every old clone is stale after the prepared databases changed,
        // not just the ones this run reuses.
        $databases = $pdo->query('SELECT datname FROM pg_database')->fetchAll(PDO::FETCH_COLUMN);
        foreach ($databases as $database) {
            if (
                !is_string($database)
                || !str_starts_with($database, $prepared)
            ) {
                continue;
            }

            $suffix = substr(
                $database,
                strlen($prepared),
            );
            if (
                '' === $suffix
                || !ctype_digit($suffix)
            ) {
                continue;
            }

            $pdo->exec(sprintf(
                'DROP DATABASE IF EXISTS %s WITH (FORCE)',
                identifier($database),
            ));
        }
    }

    for ($token = 1; $token <= $count; ++$token) {
        $target = sprintf(
            '%s%s',
            $prepared,
            $token,
        );

        if ($reuse) {
            $existsTarget = $pdo->prepare('SELECT 1 FROM pg_database WHERE datname = :name');
            $existsTarget->execute(['name' => $target]);
            if (false !== $existsTarget->fetchColumn()) {
                continue;
            }
        }

        try {
            $pdo->exec(sprintf(
                'CREATE DATABASE %s TEMPLATE %s',
                identifier($target),
                identifier($prepared),
            ));
        } catch (PDOException $exception) {
            throw new RuntimeException(
                sprintf(
                    'Could not clone %s to %s.',
                    $prepared,
                    $target,
                ),
                0,
                $exception,
            );
        }
    }
}

for ($token = 1; $token <= $count; ++$token) {
    removeDirectory(sprintf(
        '%s/var/cache/test/%d/pools',
        $projectDir,
        $token,
    ));
}

$markerDirectory = dirname($marker);
if (!is_dir($markerDirectory)) {
    mkdir(
        $markerDirectory,
        0o777,
        true,
    );
}

file_put_contents(
    $marker,
    (string) $count,
);
