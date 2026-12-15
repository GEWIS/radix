<?php

declare(strict_types=1);

namespace App\Repository\Association;

use App\Entity\Application\AbstractRevisionComment;
use App\Entity\Application\RevisionInterface;
use App\Entity\Association\BodyInformation;
use App\Entity\Association\BodyInformationRevision;
use App\Entity\Association\BodyInformationRevisionComment;
use App\Repository\Application\FindsRevisionCommentsTrait;
use App\Repository\Application\RevisionCommentRepositoryInterface;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Override;

/**
 * @extends ServiceEntityRepository<BodyInformationRevisionComment>
 */
class BodyInformationRevisionCommentRepository extends ServiceEntityRepository implements
    RevisionCommentRepositoryInterface
{
    use FindsRevisionCommentsTrait;

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct(
            $registry,
            BodyInformationRevisionComment::class,
        );
    }

    #[Override]
    public function supports(RevisionInterface $revision): bool
    {
        return $revision instanceof BodyInformationRevision;
    }

    /**
     * The whole review discussion across every revision of a body's page, oldest first.
     *
     * @return list<AbstractRevisionComment>
     */
    public function findThreadForBodyInformation(BodyInformation $information): array
    {
        return $this->findThread($information->id);
    }

    #[Override]
    protected function revisionAggregateField(): string
    {
        return 'bodyInformation';
    }
}
