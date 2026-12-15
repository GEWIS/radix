<?php

declare(strict_types=1);

namespace App\Service\Activity;

use App\Entity\Activity\Activity;
use App\Entity\Activity\ActivityRevision;
use App\Entity\Application\RevisableInterface;
use App\Entity\Application\RevisionInterface;
use App\Service\Application\StaleRevisionDeletionBlock;
use App\Service\Application\StaleRevisionPolicyInterface;
use DateTimeImmutable;
use Override;

/**
 * When an activity has been abandoned. A revision is kept until its schedule ends: a draft for a future event may
 * stay unopened for weeks and still matter, and the end time decides when it no longer does.
 */
final readonly class ActivityStaleRevisionPolicy implements StaleRevisionPolicyInterface
{
    #[Override]
    public function revisionClass(): string
    {
        return ActivityRevision::class;
    }

    #[Override]
    public function keepUntil(RevisionInterface $revision): ?DateTimeImmutable
    {
        if (!$revision instanceof ActivityRevision) {
            return null;
        }

        // A revision without an end time is a draft a user opened and closed again; no event depends on it.
        return $revision->endTime;
    }

    #[Override]
    public function deletionBlockedBy(RevisableInterface $revisable): ?StaleRevisionDeletionBlock
    {
        if (!$revisable instanceof Activity) {
            return null;
        }

        // Sign-ups are only ever on the live revision's lists, so an activity that was never approved should not have
        // any; check every revision's lists anyway before destroying anything.
        //
        // Forceable: a sign-up on the list of an activity nobody ever approved is not reachable from anywhere on the
        // site and the activity will never happen, so the nightly sweep skips it forever. An operator who has checked
        // a dry run may delete it with the activity.
        foreach ($revisable->getRevisions() as $revision) {
            foreach ($revision->getSignupLists() as $signupList) {
                if ($signupList->hasSignUps()) {
                    return StaleRevisionDeletionBlock::forceable('a sign-up list already has sign-ups');
                }
            }
        }

        return null;
    }

    #[Override]
    public function storedPaths(RevisionInterface $revision): array
    {
        return [];
    }
}
