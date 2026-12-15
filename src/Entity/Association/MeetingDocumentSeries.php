<?php

declare(strict_types=1);

namespace App\Entity\Association;

use App\Entity\Application\Traits\IdentifiableTrait;
use App\Entity\Application\Traits\TimestampableTrait;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\HasLifecycleCallbacks;
use Doctrine\ORM\Mapping\OneToMany;
use Doctrine\ORM\Mapping\OrderBy;
use SortDirection;

/**
 * One document followed across meetings: the stable identity behind every per-meeting {@see MeetingDocument} and the
 * thread in which members discuss it. The series has no name; each meeting's document uses the name it had at that
 * meeting.
 */
#[Entity]
#[HasLifecycleCallbacks]
class MeetingDocumentSeries
{
    use IdentifiableTrait;
    use TimestampableTrait;

    /** @var Collection<array-key, MeetingDocument> */
    #[OneToMany(
        targetEntity: MeetingDocument::class,
        mappedBy: 'series',
    )]
    private Collection $documents;

    /** @var Collection<array-key, MeetingDocumentComment> */
    #[OneToMany(
        targetEntity: MeetingDocumentComment::class,
        mappedBy: 'series',
        cascade: [
            'persist',
            'remove',
        ],
    )]
    #[OrderBy(value: ['createdAt' => SortDirection::Ascending])]
    private Collection $comments;

    public function __construct()
    {
        $this->documents = new ArrayCollection();
        $this->comments = new ArrayCollection();
    }

    /**
     * @return Collection<array-key, MeetingDocument>
     */
    public function getDocuments(): Collection
    {
        return $this->documents;
    }

    public function addDocument(MeetingDocument $document): void
    {
        if ($this->documents->contains($document)) {
            return;
        }

        $this->documents->add($document);
    }

    /**
     * @return Collection<array-key, MeetingDocumentComment>
     */
    public function getComments(): Collection
    {
        return $this->comments;
    }

    public function addComment(MeetingDocumentComment $comment): void
    {
        if ($this->comments->contains($comment)) {
            return;
        }

        $this->comments->add($comment);
    }
}
