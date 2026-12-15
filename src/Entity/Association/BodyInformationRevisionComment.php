<?php

declare(strict_types=1);

namespace App\Entity\Association;

use App\Entity\Application\AbstractRevisionComment;
use App\Entity\Application\RevisionInterface;
use App\Repository\Association\BodyInformationRevisionCommentRepository;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\HasLifecycleCallbacks;
use Doctrine\ORM\Mapping\JoinColumn;
use Doctrine\ORM\Mapping\ManyToOne;
use Override;
use RuntimeException;

/**
 * A single message in the review discussion thread of an {@see BodyInformationRevision}.
 */
#[Entity(repositoryClass: BodyInformationRevisionCommentRepository::class)]
#[HasLifecycleCallbacks]
class BodyInformationRevisionComment extends AbstractRevisionComment
{
    #[ManyToOne(targetEntity: BodyInformationRevision::class)]
    #[JoinColumn(nullable: false)]
    private BodyInformationRevision $revision;

    #[Override]
    public function getRevision(): BodyInformationRevision
    {
        return $this->revision;
    }

    public function setRevision(BodyInformationRevision $revision): void
    {
        $this->revision = $revision;
    }

    #[Override]
    public function attachTo(RevisionInterface $revision): void
    {
        if (!$revision instanceof BodyInformationRevision) {
            throw new RuntimeException('A comment on a body can only belong to one of its own revisions.');
        }

        $this->setRevision($revision);
    }
}
