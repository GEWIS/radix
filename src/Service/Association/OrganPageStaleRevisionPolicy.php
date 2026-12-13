<?php

declare(strict_types=1);

namespace App\Service\Association;

use App\Entity\Application\RevisableInterface;
use App\Entity\Application\RevisionInterface;
use App\Entity\Association\OrganInformationRevision;
use App\Service\Application\StaleRevisionDeletionBlock;
use App\Service\Application\StaleRevisionPolicyInterface;
use DateTimeImmutable;
use Override;

use function array_filter;
use function array_values;

/**
 * When a body's page has been abandoned. A page says nothing about when it stops being true and contains nothing
 * that would be lost when it is deleted, so a first draft that was never returned to is deleted; the body starts a
 * new page whenever it wants one, and the organ itself is governed by decisions rather than by this page.
 *
 * All four image columns are reported: an upload and the cut made from it are separate files, and a cloned revision
 * shares both with the one it came from, so all of them have to be offered back to storage for the reference check to
 * be the thing that decides.
 */
final readonly class OrganPageStaleRevisionPolicy implements StaleRevisionPolicyInterface
{
    #[Override]
    public function revisionClass(): string
    {
        return OrganInformationRevision::class;
    }

    #[Override]
    public function keepUntil(RevisionInterface $revision): ?DateTimeImmutable
    {
        return null;
    }

    #[Override]
    public function deletionBlockedBy(RevisableInterface $revisable): ?StaleRevisionDeletionBlock
    {
        return null;
    }

    #[Override]
    public function storedPaths(RevisionInterface $revision): array
    {
        if (!$revision instanceof OrganInformationRevision) {
            return [];
        }

        return array_values(array_filter(
            [
                $revision->bannerSource,
                $revision->bannerPath,
                $revision->logoSource,
                $revision->logoPath,
            ],
            static fn (?string $path): bool => null !== $path,
        ));
    }
}
