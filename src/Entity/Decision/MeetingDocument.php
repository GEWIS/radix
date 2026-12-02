<?php

declare(strict_types=1);

namespace App\Entity\Decision;

use App\Entity\Application\Traits\IdentifiableTrait;
use App\Entity\Application\Traits\TimestampableTrait;
use App\Entity\Decision\Enums\MeetingDocumentTag;
use App\Entity\User\User;
use App\Repository\Decision\MeetingDocumentRepository;
use DateTimeImmutable;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Event\PreUpdateEventArgs;
use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\HasLifecycleCallbacks;
use Doctrine\ORM\Mapping\JoinColumn;
use Doctrine\ORM\Mapping\ManyToOne;
use Doctrine\ORM\Mapping\OneToMany;
use Doctrine\ORM\Mapping\OrderBy;
use Doctrine\ORM\Mapping\PreUpdate;
use Doctrine\ORM\Mapping\UniqueConstraint;
use SortDirection;

/**
 * One meeting's appearance of a document: its agenda point, name, tags and versions at that meeting. The stable
 * identity shared across meetings is the {@see MeetingDocumentSeries}; the versions stay with each appearance, so a
 * historical meeting page shows exactly the version it had.
 *
 * A document is usually filed under an agenda point; without one it renders in the meeting-level group (documents
 * migrated from the legacy flat model, or whose point was deleted).
 */
#[Entity(repositoryClass: MeetingDocumentRepository::class)]
#[HasLifecycleCallbacks]
#[UniqueConstraint(
    name: 'meeting_document_meeting_series_uniq',
    columns: [
        'meeting_type',
        'meeting_number',
        'series_id',
    ],
)]
class MeetingDocument
{
    use IdentifiableTrait;
    use TimestampableTrait;

    /**
     * The document this meeting's appearance belongs to, shared with its appearances at other meetings.
     */
    #[ManyToOne(
        targetEntity: MeetingDocumentSeries::class,
        inversedBy: 'documents',
    )]
    #[JoinColumn(
        name: 'series_id',
        referencedColumnName: 'id',
        nullable: false,
    )]
    public private(set) MeetingDocumentSeries $series;

    #[ManyToOne(
        targetEntity: Meeting::class,
        inversedBy: 'documents',
    )]
    #[JoinColumn(
        name: 'meeting_type',
        referencedColumnName: 'type',
        nullable: false,
    )]
    #[JoinColumn(
        name: 'meeting_number',
        referencedColumnName: 'number',
        nullable: false,
    )]
    public private(set) Meeting $meeting;

    /**
     * The agenda point this document is filed under. The database falls back to `SET NULL` when a point is removed;
     * the service additionally reorders the documents into the meeting-level group.
     */
    #[ManyToOne(
        targetEntity: MeetingPoint::class,
        inversedBy: 'documents',
    )]
    #[JoinColumn(
        name: 'point_id',
        nullable: true,
        onDelete: 'SET NULL',
    )]
    public ?MeetingPoint $point = null;

    /**
     * Name of the document.
     */
    #[Column(type: Types::STRING)]
    public string $name;

    /**
     * The appearance this one was added from when the board put an existing document on a later meeting's agenda.
     * Null for a document uploaded here for the first time.
     */
    #[ManyToOne(targetEntity: self::class)]
    #[JoinColumn(
        name: 'source_document_id',
        referencedColumnName: 'id',
        nullable: true,
        onDelete: 'SET NULL',
    )]
    public private(set) ?self $sourceDocument = null;

    /**
     * When the discussion closes. Null means the start of the meeting day, which is the default for a document that is
     * discussed at the meeting itself; the board can set a later deadline for the post-meeting feedback window.
     */
    #[Column(
        type: Types::DATETIME_IMMUTABLE,
        nullable: true,
    )]
    public ?DateTimeImmutable $discussionClosesAt = null;

    /**
     * Set instead of deleting a document whose thread must remain; the member page hides it and the board can
     * restore it.
     */
    #[Column(
        type: Types::DATETIME_IMMUTABLE,
        nullable: true,
    )]
    public private(set) ?DateTimeImmutable $removedAt = null;

    #[ManyToOne(targetEntity: User::class)]
    #[JoinColumn(
        name: 'removedBy',
        referencedColumnName: 'lidnr',
        nullable: true,
        onDelete: 'SET NULL',
    )]
    public private(set) ?User $removedBy = null;

    /**
     * Determines the order in which to display the document within its agenda point or the meeting-level group.
     */
    #[Column(
        type: Types::INTEGER,
        options: ['default' => 0],
    )]
    public int $displayPosition = 0;

    /**
     * The tags that record what this meeting expects for the document.
     *
     * @var Collection<array-key, MeetingDocumentTagAssignment>
     */
    #[OneToMany(
        targetEntity: MeetingDocumentTagAssignment::class,
        mappedBy: 'document',
        cascade: [
            'persist',
            'remove',
        ],
        orphanRemoval: true,
    )]
    #[OrderBy(value: ['tag' => SortDirection::Ascending])]
    private Collection $tagAssignments;

    /**
     * The versions of this document, in upload order; members see the last one.
     *
     * @var Collection<array-key, MeetingDocumentVersion>
     */
    #[OneToMany(
        targetEntity: MeetingDocumentVersion::class,
        mappedBy: 'document',
    )]
    #[OrderBy(value: ['id' => SortDirection::Ascending])]
    private Collection $versions;

    public function __construct()
    {
        $this->tagAssignments = new ArrayCollection();
        $this->versions = new ArrayCollection();
    }

    public function setSeries(MeetingDocumentSeries $series): void
    {
        $series->addDocument($this);
        $this->series = $series;
    }

    public function setMeeting(Meeting $meeting): void
    {
        $meeting->addDocument($this);
        $this->meeting = $meeting;
    }

    public function setSourceDocument(?self $document): void
    {
        $this->sourceDocument = $document;
    }

    public function isRemoved(): bool
    {
        return null !== $this->removedAt;
    }

    public function remove(User $actor): void
    {
        $this->removedAt = new DateTimeImmutable();
        $this->removedBy = $actor;
    }

    public function restore(): void
    {
        $this->removedAt = null;
        $this->removedBy = null;
    }

    /**
     * @return list<MeetingDocumentTag>
     */
    public function getTags(): array
    {
        $tags = [];

        foreach ($this->tagAssignments as $assignment) {
            $tags[] = $assignment->tag;
        }

        return $tags;
    }

    public function hasTag(MeetingDocumentTag $tag): bool
    {
        foreach ($this->tagAssignments as $assignment) {
            if ($assignment->tag === $tag) {
                return true;
            }
        }

        return false;
    }

    public function addTag(MeetingDocumentTag $tag): void
    {
        if ($this->hasTag($tag)) {
            return;
        }

        $assignment = new MeetingDocumentTagAssignment();
        $assignment->tag = $tag;
        $assignment->setDocument($this);
    }

    public function removeTag(MeetingDocumentTag $tag): void
    {
        foreach ($this->tagAssignments as $assignment) {
            if ($assignment->tag !== $tag) {
                continue;
            }

            $this->tagAssignments->removeElement($assignment);

            return;
        }
    }

    public function addTagAssignment(MeetingDocumentTagAssignment $assignment): void
    {
        if ($this->tagAssignments->contains($assignment)) {
            return;
        }

        $this->tagAssignments->add($assignment);
    }

    /**
     * The moment the discussion closes. Without an explicit deadline it closes at the start of the meeting day, which
     * is the default for a document discussed at the meeting itself.
     */
    public function discussionDeadline(): DateTimeImmutable
    {
        return $this->discussionClosesAt ?? $this->meeting->date->setTime(
            0,
            0,
            0,
        );
    }

    /**
     * The discussion is writable only while the document has the discussion tag and its deadline has not passed.
     */
    public function isDiscussionOpen(DateTimeImmutable $now): bool
    {
        if (
            $this->isRemoved()
            || !$this->hasTag(MeetingDocumentTag::Discussion)
        ) {
            return false;
        }

        return $now < $this->discussionDeadline();
    }

    /**
     * @return Collection<array-key, MeetingDocumentVersion>
     */
    public function getVersions(): Collection
    {
        return $this->versions;
    }

    public function addVersion(MeetingDocumentVersion $version): void
    {
        $this->versions[] = $version;
    }

    public function getLatestVersion(): ?MeetingDocumentVersion
    {
        $latest = $this->versions->last();

        return false === $latest
            ? null
            : $latest;
    }

    /**
     * Override the `preUpdate` lifecycle callback to prevent updating the timestamp when changing the display position.
     */
    #[PreUpdate]
    public function preUpdate(PreUpdateEventArgs $event): void
    {
        if ($event->hasChangedField('displayPosition')) {
            return;
        }

        $this->updatedAt = new DateTimeImmutable();
    }
}
