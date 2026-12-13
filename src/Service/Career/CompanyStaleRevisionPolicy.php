<?php

declare(strict_types=1);

namespace App\Service\Career;

use App\Entity\Application\RevisableInterface;
use App\Entity\Application\RevisionInterface;
use App\Entity\Career\Company;
use App\Entity\Career\CompanyRevision;
use App\Repository\User\CompanyUserRepository;
use App\Service\Application\StaleRevisionDeletionBlock;
use App\Service\Application\StaleRevisionPolicyInterface;
use DateTimeImmutable;
use Override;

use function array_filter;
use function array_values;

/**
 * When a company profile has been abandoned. Nothing about a profile is dated, so inactivity is the only signal: a
 * company and the first draft of it only exist together, and one that has not been edited in a month was entered and
 * then abandoned.
 *
 * Both a company's accounts and its administrative timeline are deleted by the database along with the company row, so
 * anything that shows the arrangement became real (a package sold to it, an account a representative signs in with)
 * blocks its deletion.
 */
final readonly class CompanyStaleRevisionPolicy implements StaleRevisionPolicyInterface
{
    public function __construct(private CompanyUserRepository $companyUserRepository)
    {
    }

    #[Override]
    public function revisionClass(): string
    {
        return CompanyRevision::class;
    }

    #[Override]
    public function keepUntil(RevisionInterface $revision): ?DateTimeImmutable
    {
        return null;
    }

    #[Override]
    public function deletionBlockedBy(RevisableInterface $revisable): ?StaleRevisionDeletionBlock
    {
        if (!$revisable instanceof Company) {
            return null;
        }

        if (!$revisable->getPackages()->isEmpty()) {
            return StaleRevisionDeletionBlock::hard('it has already been sold a package');
        }

        if ($this->companyUserRepository->count(['company' => $revisable]) > 0) {
            return StaleRevisionDeletionBlock::hard('a representative still has an account for it');
        }

        return null;
    }

    #[Override]
    public function storedPaths(RevisionInterface $revision): array
    {
        if (!$revision instanceof CompanyRevision) {
            return [];
        }

        return array_values(array_filter(
            [
                $revision->squareLogo,
                $revision->bannerLogo,
            ],
            static fn (?string $path): bool => null !== $path,
        ));
    }
}
