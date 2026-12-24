<?php

declare(strict_types=1);

namespace App\Tests\Integration\Repository\Association;

use App\Entity\Association\BoardMember;
use App\Entity\Association\Member;
use App\Entity\Register\Enums\BoardFunctions;
use App\Repository\Association\BoardMemberRepository;
use App\Tests\Integration\DatabaseTestCase;
use App\Tests\Support\RegisterBuilder;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Override;

use function count;
use function iterator_to_array;

final class BoardMemberRepositoryTest extends DatabaseTestCase
{
    private BoardMemberRepository $repository;

    private EntityManagerInterface $register;

    private RegisterBuilder $build;

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $register = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(
            EntityManagerInterface::class,
            $register,
        );

        $this->register = $register;
        $this->repository = self::getContainer()->get(BoardMemberRepository::class);
        $this->build = new RegisterBuilder($register);
    }

    public function testCurrentBoardMembersAreOrderedByInstallationDate(): void
    {
        $page = iterator_to_array(
            $this->repository->paginateBoardMembers(
                false,
                false,
                1,
                5000,
            ),
            false,
        );

        self::assertNotEmpty($page);

        // The database's clock, the one the query filtered with: PHP's now and the database's
        // now are not the same clock, and a row on the boundary would otherwise read either
        // way.
        $now = new DateTimeImmutable(
            (string) $this->register->getConnection()->fetchOne(
                'SELECT CURRENT_TIMESTAMP',
            ),
        );
        $previous = null;
        foreach ($page as $boardMember) {
            self::assertLessThanOrEqual(
                $now,
                $boardMember->installDate,
            );
            self::assertTrue(
                null === $boardMember->releaseDate || $boardMember->releaseDate > $now,
            );
            self::assertTrue(
                null === $boardMember->dischargeDate || $boardMember->dischargeDate > $now,
            );
            self::assertFalse($boardMember->member->deleted);

            if (null !== $previous) {
                self::assertLessThanOrEqual(
                    $previous,
                    $boardMember->installDate,
                );
            }

            $previous = $boardMember->installDate;
        }
    }

    public function testIncludingFormerMembersReturnsAtLeastTheCurrentBoard(): void
    {
        $current = count(iterator_to_array($this->repository->paginateBoardMembers(
            false,
            false,
            1,
            5000,
        )));
        $former = count(iterator_to_array($this->repository->paginateBoardMembers(
            true,
            false,
            1,
            5000,
        )));

        self::assertGreaterThan(
            $current,
            $former,
        );
    }

    public function testADeletedBoardMemberOnlyAppearsWhenDeletedMembersAreIncluded(): void
    {
        $meeting = $this->build->meeting();
        $member = $this->build->member();
        $this->build->installBoard(
            $meeting,
            $member,
        );
        $member->deleted = true;
        $this->register->flush();

        $withoutDeleted = $this->memberNumbers($this->repository->paginateBoardMembers(
            true,
            false,
            1,
            5000,
        ));
        $withDeleted = $this->memberNumbers($this->repository->paginateBoardMembers(
            true,
            true,
            1,
            5000,
        ));

        self::assertNotContains(
            $member->lidnr,
            $withoutDeleted,
        );
        self::assertContains(
            $member->lidnr,
            $withDeleted,
        );
    }

    public function testTheAssociationYearWindowEndsWhereTheNextYearStarts(): void
    {
        $meeting = $this->build->meeting();
        $member = $this->build->member();

        // July 1st is the association-year boundary: the day a new board takes office. An
        // installation on that day belongs to the year starting there and to no earlier year.
        $this->build->installBoard(
            $meeting,
            $member,
            date: '2024-07-01',
        );

        self::assertContains(
            $member->lidnr,
            $this->repository->findMembersOfAssociationYear(2024),
        );
        self::assertNotContains(
            $member->lidnr,
            $this->repository->findMembersOfAssociationYear(2023),
        );
    }

    public function testThePageSizeIsApplied(): void
    {
        $page = iterator_to_array(
            $this->repository->paginateBoardMembers(
                true,
                true,
                1,
                2,
            ),
            false,
        );

        self::assertCount(
            2,
            $page,
        );
    }

    /**
     * The current-board rule at its three boundaries: the installation date is inclusive, the
     * release date and the discharge date are exclusive.
     */
    public function testFindMembersByDateIsInclusiveOnInstallAndExclusiveOnReleaseAndDischarge(): void
    {
        $boundary = new DateTimeImmutable('2026-07-01');

        $installed = $this->build->member();
        $released = $this->build->member();
        $discharged = $this->build->member();

        // Installed on the boundary itself.
        $this->build->installBoard(
            $this->build->meeting(),
            $installed,
            date: '2026-07-01',
        );

        // Released on the boundary itself.
        $releasedInstallation = $this->build->installBoard(
            $this->build->meeting(),
            $released,
            date: '2026-06-01',
        );
        $this->build->releaseBoard(
            $this->build->meeting(),
            $releasedInstallation,
            '2026-07-01',
        );

        // Discharged on the boundary itself, and never released: the discharge predicate is
        // the one that has to refuse it.
        $dischargedInstallation = $this->build->installBoard(
            $this->build->meeting(),
            $discharged,
            date: '2026-06-01',
        );
        $this->build->dischargeBoard(
            $this->build->meeting(
                date: '2026-07-01',
            ),
            $dischargedInstallation,
        );

        $onBoundary = $this->repository->findMembersByDate(
            $boundary,
        );
        self::assertContains(
            $installed->lidnr,
            $onBoundary,
        );
        self::assertNotContains(
            $released->lidnr,
            $onBoundary,
        );
        self::assertNotContains(
            $discharged->lidnr,
            $onBoundary,
        );

        // The day before the boundary: the one installed on it is not yet installed, and the
        // other two are still serving.
        $dayBefore = $this->repository->findMembersByDate(
            new DateTimeImmutable('2026-06-30'),
        );
        self::assertNotContains(
            $installed->lidnr,
            $dayBefore,
        );
        self::assertContains(
            $released->lidnr,
            $dayBefore,
        );
        self::assertContains(
            $discharged->lidnr,
            $dayBefore,
        );
    }

    /**
     * The function filter narrows to the function, and the same boundaries apply.
     */
    public function testFindCurrentLidnrsByFunctionNarrowsToTheFunctionAndTheSameBoundaries(): void
    {
        $boundary = new DateTimeImmutable('2026-07-01');

        $chair = $this->build->member();
        $secretary = $this->build->member();
        $releasedSecretary = $this->build->member();

        $this->build->installBoard(
            $this->build->meeting(),
            $chair,
            BoardFunctions::Chair,
            '2026-07-01',
        );
        $this->build->installBoard(
            $this->build->meeting(),
            $secretary,
            BoardFunctions::Secretary,
            '2026-06-01',
        );
        $releasedInstallation = $this->build->installBoard(
            $this->build->meeting(),
            $releasedSecretary,
            BoardFunctions::Secretary,
            '2026-06-01',
        );
        $this->build->releaseBoard(
            $this->build->meeting(),
            $releasedInstallation,
            '2026-07-01',
        );

        $currentChairs = $this->repository->findCurrentLidnrsByFunction(
            BoardFunctions::Chair,
            $boundary,
        );
        self::assertContains(
            $chair->lidnr,
            $currentChairs,
        );
        self::assertNotContains(
            $secretary->lidnr,
            $currentChairs,
        );
        self::assertNotContains(
            $releasedSecretary->lidnr,
            $currentChairs,
        );

        $currentSecretaries = $this->repository->findCurrentLidnrsByFunction(
            BoardFunctions::Secretary,
            $boundary,
        );
        self::assertContains(
            $secretary->lidnr,
            $currentSecretaries,
        );
        self::assertNotContains(
            $releasedSecretary->lidnr,
            $currentSecretaries,
        );

        // The day before the boundary: the chair installed on it is not yet installed, and the
        // secretary released on it is still serving.
        self::assertNotContains(
            $chair->lidnr,
            $this->repository->findCurrentLidnrsByFunction(
                BoardFunctions::Chair,
                new DateTimeImmutable('2026-06-30'),
            ),
        );
        self::assertContains(
            $releasedSecretary->lidnr,
            $this->repository->findCurrentLidnrsByFunction(
                BoardFunctions::Secretary,
                new DateTimeImmutable('2026-06-30'),
            ),
        );
    }

    /**
     * The transition group: the release date is inclusive, the discharge date exclusive.
     */
    public function testFindReleasedButUndischargedLidnrsByFunctionIsInclusiveOnReleaseAndExclusiveOnDischarge(): void
    {
        $boundary = new DateTimeImmutable('2026-07-01');

        $released = $this->build->member();
        $discharged = $this->build->member();

        $releasedInstallation = $this->build->installBoard(
            $this->build->meeting(),
            $released,
            BoardFunctions::Treasurer,
            '2026-06-01',
        );
        $this->build->releaseBoard(
            $this->build->meeting(),
            $releasedInstallation,
            '2026-07-01',
        );

        $dischargedInstallation = $this->build->installBoard(
            $this->build->meeting(),
            $discharged,
            BoardFunctions::Treasurer,
            '2026-06-01',
        );
        $this->build->releaseBoard(
            $this->build->meeting(),
            $dischargedInstallation,
            '2026-07-01',
        );
        $this->build->dischargeBoard(
            $this->build->meeting(
                date: '2026-09-01',
            ),
            $dischargedInstallation,
        );

        // Released on the boundary: in the transition from the release date itself.
        self::assertContains(
            $released->lidnr,
            $this->repository->findReleasedButUndischargedLidnrsByFunction(
                BoardFunctions::Treasurer,
                $boundary,
            ),
        );

        // The day before the release: not yet released.
        self::assertNotContains(
            $released->lidnr,
            $this->repository->findReleasedButUndischargedLidnrsByFunction(
                BoardFunctions::Treasurer,
                new DateTimeImmutable('2026-06-30'),
            ),
        );

        // Discharged on 2026-09-01: still in the transition the day before it, out of it on
        // the discharge date itself.
        self::assertContains(
            $discharged->lidnr,
            $this->repository->findReleasedButUndischargedLidnrsByFunction(
                BoardFunctions::Treasurer,
                new DateTimeImmutable('2026-08-31'),
            ),
        );
        self::assertNotContains(
            $discharged->lidnr,
            $this->repository->findReleasedButUndischargedLidnrsByFunction(
                BoardFunctions::Treasurer,
                new DateTimeImmutable('2026-09-01'),
            ),
        );
    }

    /**
     * A hidden, expired or deleted member is in no group, whatever the date.
     */
    public function testTheGroupQueriesLeaveHiddenExpiredAndDeletedMembersOut(): void
    {
        $meeting = $this->build->meeting();
        $on = new DateTimeImmutable('2026-08-01');

        $hidden = $this->build->member();
        $expired = $this->build->member();
        $deleted = $this->build->member();
        $active = $this->build->member();

        foreach (
            [
                $hidden,
                $expired,
                $deleted,
                $active,
            ] as $member
        ) {
            $this->build->installBoard(
                $meeting,
                $member,
                date: '2026-07-01',
            );
        }

        $projection = $this->entityManager->getRepository(
            Member::class,
        );

        $hiddenRow = $projection->find(
            $hidden->lidnr,
        );
        self::assertNotNull($hiddenRow);
        $hiddenRow->hidden = true;

        $expiredRow = $projection->find(
            $expired->lidnr,
        );
        self::assertNotNull($expiredRow);
        $expiredRow->expiration = new DateTimeImmutable(
            '-1 day',
        );

        $deletedRow = $projection->find(
            $deleted->lidnr,
        );
        self::assertNotNull($deletedRow);
        $deletedRow->deleted = true;

        $this->entityManager->flush();

        $found = $this->repository->findMembersByDate(
            $on,
        );
        self::assertContains(
            $active->lidnr,
            $found,
        );
        self::assertNotContains(
            $hidden->lidnr,
            $found,
        );
        self::assertNotContains(
            $expired->lidnr,
            $found,
        );
        self::assertNotContains(
            $deleted->lidnr,
            $found,
        );
    }

    /**
     * @param iterable<BoardMember> $page
     *
     * @return list<int>
     */
    private function memberNumbers(iterable $page): array
    {
        $numbers = [];
        foreach ($page as $boardMember) {
            $numbers[] = $boardMember->member->lidnr;
        }

        return $numbers;
    }
}
