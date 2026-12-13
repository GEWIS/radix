<?php

declare(strict_types=1);

namespace App\Entity\Association;

use App\Entity\Application\Traits\IdentifiableTrait;
use App\Entity\Application\Traits\TimestampableTrait;
use App\Entity\Association\Enums\MeetingDocumentCommentReactionType;
use App\Entity\Association\Enums\MeetingDocumentCommentRemovalKind;
use App\Entity\Association\Enums\MeetingDocumentCommentRemovalReason;
use App\Entity\User\User;
use App\Repository\Association\MeetingDocumentCommentRepository;
use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\HasLifecycleCallbacks;
use Doctrine\ORM\Mapping\JoinColumn;
use Doctrine\ORM\Mapping\ManyToOne;
use Doctrine\ORM\Mapping\OneToMany;
use Doctrine\ORM\Mapping\OrderBy;
use SortDirection;

/**
 * One message in the discussion of a meeting document. The thread belongs to the document's series, so it remains
 * when the document is added to another meeting.
 *
 * A removed comment is never deleted: the body stays in the record, members see a notice that it was removed, and the
 * board still sees the original text. The author name, document name and version label are snapshots, because
 * removing the member, the meeting placement or the version must not change what the comment refers to.
 *
 * @phpstan-type MeetingDocumentCommentGdprArrayType = array{
 *     id: ?int,
 *     document: string,
 *     documentVersion: ?string,
 *     author: string,
 *     body: string,
 *     createdAt: string,
 *     parentId: ?int,
 *     removedAt: ?string,
 *     removalKind: ?string,
 *     removalReason: ?string,
 *     removalReasonText: ?string,
 * }
 */
#[Entity(repositoryClass: MeetingDocumentCommentRepository::class)]
#[HasLifecycleCallbacks]
class MeetingDocumentComment
{
    use IdentifiableTrait;
    use TimestampableTrait;

    public const int MAX_BODY_LENGTH = 5000;

    public const int MAX_REASON_TEXT_LENGTH = 1000;

    #[ManyToOne(
        targetEntity: MeetingDocumentSeries::class,
        inversedBy: 'comments',
    )]
    #[JoinColumn(
        name: 'series_id',
        referencedColumnName: 'id',
        nullable: false,
        onDelete: 'CASCADE',
    )]
    private MeetingDocumentSeries $series;

    #[ManyToOne(
        targetEntity: self::class,
        inversedBy: 'replies',
    )]
    #[JoinColumn(
        name: 'parent_id',
        referencedColumnName: 'id',
        nullable: true,
        onDelete: 'CASCADE',
    )]
    private ?self $parent = null;

    /** @var Collection<array-key, self> */
    #[OneToMany(
        targetEntity: self::class,
        mappedBy: 'parent',
        cascade: [
            'persist',
            'remove',
        ],
    )]
    #[OrderBy(value: ['createdAt' => SortDirection::Ascending])]
    private Collection $replies;

    #[ManyToOne(targetEntity: Member::class)]
    #[JoinColumn(
        name: 'author_lidnr',
        referencedColumnName: 'lidnr',
        nullable: true,
        onDelete: 'SET NULL',
    )]
    private ?Member $author = null;

    /**
     * The author's name at the time of writing. Preserved when the member leaves the register.
     */
    #[Column(type: Types::STRING)]
    public string $authorName;

    /**
     * The document name at the time of writing, so the GDPR export and a removed comment record what was discussed.
     */
    #[Column(type: Types::STRING)]
    public string $documentName;

    /**
     * The version label the comment was written about. A later upload must not change what an earlier comment refers
     * to.
     */
    #[Column(
        type: Types::STRING,
        nullable: true,
    )]
    public ?string $postedUnderVersionLabel = null;

    #[Column(type: Types::TEXT)]
    public string $body;

    /**
     * The meeting appearance the comment was written under, for context in a thread that spans meetings. An
     * appearance is hard-deleted only once no comment was posted under it; the thread views also skip comments
     * whose appearance is gone, so rows removed outside the application do not break the thread.
     */
    #[ManyToOne(targetEntity: MeetingDocument::class)]
    #[JoinColumn(
        name: 'posted_under_id',
        referencedColumnName: 'id',
        nullable: true,
        onDelete: 'SET NULL',
    )]
    private ?MeetingDocument $postedUnder = null;

    #[Column(
        type: Types::DATETIME_IMMUTABLE,
        nullable: true,
    )]
    private ?DateTimeImmutable $removedAt = null;

    #[ManyToOne(targetEntity: User::class)]
    #[JoinColumn(
        name: 'removedBy',
        referencedColumnName: 'lidnr',
        nullable: true,
        onDelete: 'SET NULL',
    )]
    private ?User $removedBy = null;

    #[Column(
        type: Types::DATETIME_IMMUTABLE,
        nullable: true,
    )]
    private ?DateTimeImmutable $lockedAt = null;

    #[ManyToOne(targetEntity: User::class)]
    #[JoinColumn(
        name: 'lockedBy',
        referencedColumnName: 'lidnr',
        nullable: true,
        onDelete: 'SET NULL',
    )]
    private ?User $lockedBy = null;

    #[Column(
        type: Types::STRING,
        length: 16,
        enumType: MeetingDocumentCommentRemovalKind::class,
        nullable: true,
    )]
    private ?MeetingDocumentCommentRemovalKind $removalKind = null;

    #[Column(
        type: Types::STRING,
        length: 16,
        enumType: MeetingDocumentCommentRemovalReason::class,
        nullable: true,
    )]
    private ?MeetingDocumentCommentRemovalReason $removalReason = null;

    #[Column(
        type: Types::TEXT,
        nullable: true,
    )]
    private ?string $removalReasonText = null;

    /** @var Collection<array-key, MeetingDocumentCommentReaction> */
    #[OneToMany(
        targetEntity: MeetingDocumentCommentReaction::class,
        mappedBy: 'comment',
        cascade: [
            'persist',
            'remove',
        ],
        orphanRemoval: true,
    )]
    private Collection $reactions;

    public function __construct()
    {
        $this->replies = new ArrayCollection();
        $this->reactions = new ArrayCollection();
    }

    public function getSeries(): MeetingDocumentSeries
    {
        return $this->series;
    }

    public function setSeries(MeetingDocumentSeries $series): void
    {
        $series->addComment($this);
        $this->series = $series;
    }

    public function getParent(): ?self
    {
        return $this->parent;
    }

    public function setParent(?self $parent): void
    {
        $this->parent = $parent;
        $parent?->addReply($this);
    }

    /**
     * @return Collection<array-key, self>
     */
    public function getReplies(): Collection
    {
        return $this->replies;
    }

    public function addReply(self $reply): void
    {
        if ($this->replies->contains($reply)) {
            return;
        }

        $this->replies->add($reply);
    }

    public function getAuthor(): ?Member
    {
        return $this->author;
    }

    public function setAuthor(?Member $author): void
    {
        $this->author = $author;
    }

    public function getPostedUnder(): ?MeetingDocument
    {
        return $this->postedUnder;
    }

    public function setPostedUnder(?MeetingDocument $postedUnder): void
    {
        $this->postedUnder = $postedUnder;
    }

    public function isRemoved(): bool
    {
        return null !== $this->removedAt;
    }

    public function getRemovedAt(): ?DateTimeImmutable
    {
        return $this->removedAt;
    }

    public function getRemovedBy(): ?User
    {
        return $this->removedBy;
    }

    public function getRemovalKind(): ?MeetingDocumentCommentRemovalKind
    {
        return $this->removalKind;
    }

    public function getRemovalReason(): ?MeetingDocumentCommentRemovalReason
    {
        return $this->removalReason;
    }

    public function getRemovalReasonText(): ?string
    {
        return $this->removalReasonText;
    }

    public function isLocked(): bool
    {
        return null !== $this->lockedAt;
    }

    public function getLockedAt(): ?DateTimeImmutable
    {
        return $this->lockedAt;
    }

    public function getLockedBy(): ?User
    {
        return $this->lockedBy;
    }

    /**
     * A locked comment closes its replies and reactions as well, so a comment is locked when it or any parent is.
     */
    public function isThreadLocked(): bool
    {
        $comment = $this;

        while (null !== $comment) {
            if (
                $comment->isRemoved()
                || $comment->isLocked()
            ) {
                return true;
            }

            $comment = $comment->getParent();
        }

        return false;
    }

    public function lock(User $actor): void
    {
        $this->lockedAt = new DateTimeImmutable();
        $this->lockedBy = $actor;
    }

    public function unlock(): void
    {
        $this->lockedAt = null;
        $this->lockedBy = null;
    }

    public function withdraw(User $actor): void
    {
        $this->removedAt = new DateTimeImmutable();
        $this->removedBy = $actor;
        $this->removalKind = MeetingDocumentCommentRemovalKind::Withdrawn;
        $this->removalReason = null;
        $this->removalReasonText = null;
        $this->lock($actor);
    }

    public function removeByBoard(
        User $actor,
        MeetingDocumentCommentRemovalReason $reason,
        ?string $reasonText,
    ): void {
        $this->removedAt = new DateTimeImmutable();
        $this->removedBy = $actor;
        $this->removalKind = MeetingDocumentCommentRemovalKind::RemovedByBoard;
        $this->removalReason = $reason;
        $this->removalReasonText = $reasonText;
        $this->lock($actor);
    }

    public function restore(): void
    {
        $this->removedAt = null;
        $this->removedBy = null;
        $this->removalKind = null;
        $this->removalReason = null;
        $this->removalReasonText = null;
        $this->unlock();
    }

    /**
     * @return Collection<array-key, MeetingDocumentCommentReaction>
     */
    public function getReactions(): Collection
    {
        return $this->reactions;
    }

    public function addReaction(MeetingDocumentCommentReaction $reaction): void
    {
        if ($this->reactions->contains($reaction)) {
            return;
        }

        $this->reactions->add($reaction);
        $reaction->comment = $this;
    }

    public function removeReaction(MeetingDocumentCommentReaction $reaction): void
    {
        $this->reactions->removeElement($reaction);
    }

    /**
     * @return array<string, int>
     */
    public function getReactionCounts(): array
    {
        $counts = [];

        foreach ($this->reactions as $reaction) {
            $type = $reaction->type->value;
            $counts[$type] = ($counts[$type] ?? 0) + 1;
        }

        return $counts;
    }

    public function getReactionOf(Member $member): ?MeetingDocumentCommentReactionType
    {
        foreach ($this->reactions as $reaction) {
            if ($reaction->member?->lidnr !== $member->lidnr) {
                continue;
            }

            return $reaction->type;
        }

        return null;
    }

    /**
     * @return MeetingDocumentCommentGdprArrayType
     */
    public function toGdprArray(): array
    {
        return [
            'id' => $this->id,
            'document' => $this->documentName,
            'documentVersion' => $this->postedUnderVersionLabel,
            'author' => $this->authorName,
            'body' => $this->body,
            'createdAt' => $this->getCreatedAt()->format(DateTimeInterface::ATOM),
            'parentId' => $this->parent?->id,
            'removedAt' => $this->removedAt?->format(DateTimeInterface::ATOM),
            'removalKind' => $this->removalKind?->value,
            'removalReason' => $this->removalReason?->value,
            'removalReasonText' => $this->removalReasonText,
        ];
    }
}
