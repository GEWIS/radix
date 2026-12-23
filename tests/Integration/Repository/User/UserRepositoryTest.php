<?php

declare(strict_types=1);

namespace App\Tests\Integration\Repository\User;

use App\Repository\User\UserRepository;
use App\Tests\Integration\DatabaseTestCase;
use Override;

use function array_column;

final class UserRepositoryTest extends DatabaseTestCase
{
    private UserRepository $repository;

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->repository = self::getContainer()->get(UserRepository::class);
    }

    public function testLoadUserByIdentifierAcceptsNumberAndMNumber(): void
    {
        self::assertSame(
            8030,
            $this->repository->loadUserByIdentifier('8030')?->lidnr,
        );
        self::assertSame(
            8030,
            $this->repository->loadUserByIdentifier('m8030')?->lidnr,
        );
        self::assertNull($this->repository->loadUserByIdentifier('nobody@example.invalid'));
        self::assertNull($this->repository->loadUserByIdentifier('999999'));
    }

    public function testFindByLidnrsWithRolesIsABulkLookup(): void
    {
        $users = $this->repository->findByLidnrsWithRoles([
            8000,
            8001,
        ]);

        self::assertEqualsCanonicalizing(
            [
                8000,
                8001,
            ],
            array_column(
                $users,
                'lidnr',
            ),
        );

        self::assertSame(
            [],
            $this->repository->findByLidnrsWithRoles([]),
        );
    }
}
