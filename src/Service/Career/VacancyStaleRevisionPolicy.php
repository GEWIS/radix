<?php

declare(strict_types=1);

namespace App\Service\Career;

use App\Entity\Application\RevisableInterface;
use App\Entity\Application\RevisionInterface;
use App\Entity\Career\VacancyRevision;
use App\Service\Application\StaleRevisionDeletionBlock;
use App\Service\Application\StaleRevisionPolicyInterface;
use DateTimeImmutable;
use Override;

/**
 * When a vacancy has been abandoned. A posting is dated the way an activity is: it is kept until the application
 * window closes, because a vacancy still taking applications is still live however quiet the company has been. The
 * attachment a vacancy names is a link the company hosts itself, so there is nothing stored to reclaim.
 */
final readonly class VacancyStaleRevisionPolicy implements StaleRevisionPolicyInterface
{
    #[Override]
    public function revisionClass(): string
    {
        return VacancyRevision::class;
    }

    #[Override]
    public function keepUntil(RevisionInterface $revision): ?DateTimeImmutable
    {
        if (!$revision instanceof VacancyRevision) {
            return null;
        }

        return $revision->endDate;
    }

    #[Override]
    public function deletionBlockedBy(RevisableInterface $revisable): ?StaleRevisionDeletionBlock
    {
        return null;
    }

    #[Override]
    public function storedPaths(RevisionInterface $revision): array
    {
        return [];
    }
}
