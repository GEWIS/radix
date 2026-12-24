<?php

declare(strict_types=1);

namespace App\Tests\Integration\Repository\User;

use App\Entity\Association\Body;
use App\Repository\Association\BodyRepository;
use App\Repository\User\GroupRepository;
use App\Tests\Integration\DatabaseTestCase;
use App\Tests\Support\BuildsScimAdministration;

/**
 * The group queries the sync administration and the sync itself run on: the name collision check,
 * the transitive ancestor walk that keeps a containment cycle from looping, and the member counts
 * that count member memberships rather than containments.
 */
final class GroupRepositoryTest extends DatabaseTestCase
{
    use BuildsScimAdministration;

    private GroupRepository $repository;

    protected function setUp(): void
    {
        parent::setUp();

        $this->repository = self::getContainer()->get(
            GroupRepository::class,
        );
    }

    public function testDisplayNameExistsFindsAnotherGroupsNameAndExcludesTheGroupItself(): void
    {
        $group = $this->aCustomGroup(
            $this->anBody(),
            'Taken name',
        );

        self::assertTrue(
            $this->repository->displayNameExists(
                'Taken name',
                null,
            ),
        );
        self::assertFalse(
            $this->repository->displayNameExists(
                'Free name',
                null,
            ),
        );
        // The group's own name does not make itself taken: a group renamed to its own name is
        // not a collision.
        self::assertFalse(
            $this->repository->displayNameExists(
                'Taken name',
                $group,
            ),
        );
    }

    public function testFindAncestorSourceKeysWalksUpAndStopsAtCycles(): void
    {
        $body = $this->anBody();
        $child = $this->aCustomGroup(
            $body,
            'Child',
        );
        $middle = $this->aCustomGroup(
            $body,
            'Middle',
        );
        $top = $this->aCustomGroup(
            $body,
            'Top',
        );
        $top->addNestedGroup(
            $middle,
        );
        $middle->addNestedGroup(
            $child,
        );
        $this->entityManager->flush();

        self::assertSame(
            [
                (string) $middle->sourceKey,
                (string) $top->sourceKey,
            ],
            $this->repository->findAncestorSourceKeys(
                (int) $child->id,
            ),
        );

        // Closing the cycle cannot loop: the walk stops at the groups it has already visited.
        // The child becomes its own ancestor through the cycle, and its key is part of the
        // result: the source contains the union of the memberships, and the child is in that
        // union.
        $child->addNestedGroup(
            $top,
        );
        $this->entityManager->flush();

        self::assertSame(
            [
                (string) $middle->sourceKey,
                (string) $top->sourceKey,
                (string) $child->sourceKey,
            ],
            $this->repository->findAncestorSourceKeys(
                (int) $child->id,
            ),
        );
    }

    private function anBody(): Body
    {
        $body = self::getContainer()->get(
            BodyRepository::class,
        )->findAll()[0];
        self::assertInstanceOf(
            Body::class,
            $body,
        );

        return $body;
    }
}
