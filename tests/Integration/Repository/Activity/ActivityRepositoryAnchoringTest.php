<?php

declare(strict_types=1);

namespace App\Tests\Integration\Repository\Activity;

use App\Entity\Activity\Activity;
use App\Entity\Application\Enums\RevisionStatus;
use App\Entity\Association\Body;
use App\Entity\Association\Member;
use App\Repository\Activity\ActivityRepository;
use App\Tests\Integration\DatabaseTestCase;

use function array_diff;
use function array_intersect;
use function sprintf;

/**
 * The revision model means every query has to pick the right revision to anchor on, and getting it wrong leaks drafts.
 * These pin the anchors against the seed: the public overview surfaces only activities with a live (approved)
 * revision, the admin "pending" list anchors on the WORKING revision's status, and the admin "approved" list returns
 * only approved working revisions. Visibility scoping is covered too: by the member's own work, and by the working
 * revision's body (the seed assigns the workflow examples to GETÉST and the disjoint KEUR, so body scope can be
 * shown to be specific).
 *
 * The parallel Vacancy/Company repositories share this anchoring but the career domain has no fixtures yet, so they
 * are not covered.
 */
final class ActivityRepositoryAnchoringTest extends DatabaseTestCase
{
    public function testPublicOverviewSurfacesOnlyActivitiesWithALiveRevision(): void
    {
        $overview = $this->repository()->findForOverview(
            false,
            null,
            '',
            'en',
            null,
            [],
            null,
            false,
            null,
            null,
            100,
            0,
        );
        $ids = $this->ids($overview);

        self::assertNotEmpty($ids);
        // The non-approved activities (no live revision) never surface publicly, even though their dates are upcoming.
        self::assertEmpty(array_intersect(
            $ids,
            $this->activityIds(false),
        ));
    }

    public function testFindPendingForAdminScopedToAMemberShowsOnlyTheirOwnWork(): void
    {
        $pending = $this->repository()->findPendingForAdmin(
            $this->member(8013),
            [],
            1,
            100,
        );
        $ids = $this->ids($pending);

        // Their own (in-review) activity is visible.
        self::assertContains(
            $this->activityIdByCreator(
                8013,
                false,
            ),
            $ids,
        );
        // Another member's (rejected) activity is not.
        self::assertNotContains(
            $this->activityIdByCreator(
                8012,
                false,
            ),
            $ids,
        );
        // Nothing approved slipped in.
        self::assertEmpty(array_diff(
            $ids,
            $this->activityIds(false),
        ));
    }

    public function testFindApprovedForAdminScopedToAMemberShowsOnlyTheirOwnApprovedWork(): void
    {
        $approved = $this->repository()->findApprovedForAdmin(
            $this->member(8013),
            [],
            1,
            100,
        );
        $ids = $this->ids($approved);

        // Their own approved activity is visible.
        self::assertContains(
            $this->activityIdByCreator(
                8013,
                true,
            ),
            $ids,
        );
        // Another member's approved activity is not.
        self::assertNotContains(
            $this->activityIdByCreator(
                8012,
                true,
            ),
            $ids,
        );
        // Nothing whose working revision is not approved slipped in.
        self::assertEmpty(array_diff(
            $ids,
            $this->activityIds(true),
        ));
    }

    public function testFindPendingForAdminScopedByBodyShowsThatBodiesDraftsToANonAuthorMember(): void
    {
        $getest = $this->bodyId('GETÉST');

        // Member 8005 is in GETÉST but creates/authors nothing non-approved, so every pending activity they see is
        // there purely via the body scope: exactly GETÉST's non-approved work.
        $pending = $this->repository()->findPendingForAdmin(
            $this->member(8005),
            [$getest],
            1,
            100,
        );

        self::assertEqualsCanonicalizing(
            $this->nonApprovedActivityIdsForBody($getest),
            $this->ids($pending),
        );
    }

    public function testBodyScopeIsSpecificToTheGivenBody(): void
    {
        $getest = $this->bodyId('GETÉST');
        $keur = $this->bodyId('KEUR');

        $viaGetest = $this->ids($this->repository()->findPendingForAdmin(
            $this->member(8005),
            [$getest],
            1,
            100,
        ));
        $viaKeur = $this->ids($this->repository()->findPendingForAdmin(
            $this->member(8025),
            [$keur],
            1,
            100,
        ));

        // Each body's member sees their own body's drafts.
        self::assertEqualsCanonicalizing(
            $this->nonApprovedActivityIdsForBody($getest),
            $viaGetest,
        );
        self::assertEqualsCanonicalizing(
            $this->nonApprovedActivityIdsForBody($keur),
            $viaKeur,
        );
        // Never the other body's (body scope is not "any body I am in sees everything").
        self::assertEmpty(array_intersect(
            $viaGetest,
            $this->nonApprovedActivityIdsForBody($keur),
        ));
    }

    public function testWithoutBodyScopeBodyMembershipGrantsNothing(): void
    {
        // Same member as the body-scoped test, but with no body passed: membership alone grants no visibility, and
        // 8005 created/authored nothing non-approved, so the pending list is empty.
        self::assertEmpty($this->ids($this->repository()->findPendingForAdmin(
            $this->member(8005),
            [],
            1,
            100,
        )));
    }

    private function repository(): ActivityRepository
    {
        return $this->entityManager->getRepository(Activity::class);
    }

    private function member(int $lidnr): Member
    {
        $member = $this->entityManager->getRepository(Member::class)->find($lidnr);
        self::assertInstanceOf(
            Member::class,
            $member,
            sprintf(
                'The seed is expected to contain member %d.',
                $lidnr,
            ),
        );

        return $member;
    }

    /**
     * The ids of the activities whose WORKING revision is (not) approved, straight from the database, to compare the
     * repository's anchoring against.
     *
     * @return int[]
     */
    private function activityIds(bool $approved): array
    {
        $activities = $this->entityManager->createQueryBuilder()
            ->select('a')
            ->from(
                Activity::class,
                'a',
            )
            ->join(
                'a.currentRevision',
                'cr',
            )
            ->where($approved ? 'cr.status = :approved' : 'cr.status <> :approved')
            ->setParameter(
                'approved',
                RevisionStatus::Approved->value,
            )
            ->getQuery()
            ->getResult();

        return $this->ids($activities);
    }

    /**
     * The ids of the non-approved activities whose WORKING revision is organised by the given body, to compare the
     * repository's body scoping against.
     *
     * @return int[]
     */
    private function nonApprovedActivityIdsForBody(int $bodyId): array
    {
        $activities = $this->entityManager->createQueryBuilder()
            ->select('a')
            ->from(
                Activity::class,
                'a',
            )
            ->join(
                'a.currentRevision',
                'cr',
            )
            ->where('cr.status <> :approved')
            ->andWhere('IDENTITY(cr.body) = :bodyId')
            ->setParameter(
                'approved',
                RevisionStatus::Approved->value,
            )
            ->setParameter(
                'bodyId',
                $bodyId,
            )
            ->getQuery()
            ->getResult();

        return $this->ids($activities);
    }

    private function bodyId(string $abbr): int
    {
        $body = $this->entityManager->getRepository(Body::class)->findOneBy(['abbr' => $abbr]);
        self::assertInstanceOf(
            Body::class,
            $body,
            sprintf(
                'The seed is expected to contain the %s body.',
                $abbr,
            ),
        );

        return (int) $body->id;
    }

    private function activityIdByCreator(
        int $lidnr,
        bool $approved,
    ): int {
        $activity = $this->entityManager->createQueryBuilder()
            ->select('a')
            ->from(
                Activity::class,
                'a',
            )
            ->join(
                'a.currentRevision',
                'cr',
            )
            ->where('IDENTITY(a.creator) = :lidnr')
            ->andWhere($approved ? 'cr.status = :approved' : 'cr.status <> :approved')
            ->setParameter(
                'lidnr',
                $lidnr,
            )
            ->setParameter(
                'approved',
                RevisionStatus::Approved->value,
            )
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
        self::assertInstanceOf(
            Activity::class,
            $activity,
            sprintf(
                'The seed is expected to contain a %s activity created by member %d.',
                $approved ? 'approved' : 'non-approved',
                $lidnr,
            ),
        );

        return (int) $activity->id;
    }

    /**
     * @param iterable<mixed> $activities
     *
     * @return int[]
     */
    private function ids(iterable $activities): array
    {
        $ids = [];
        foreach ($activities as $activity) {
            self::assertInstanceOf(
                Activity::class,
                $activity,
            );
            $ids[] = (int) $activity->id;
        }

        return $ids;
    }
}
