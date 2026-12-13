<?php

declare(strict_types=1);

namespace App\Entity\Association;

use App\Entity\Application\Traits\IdentifiableTrait;
use App\Entity\Application\Traits\TimestampableTrait;
use App\Entity\Association\Enums\MeetingDocumentCommentReactionType;
use App\Repository\Association\MeetingDocumentCommentReactionRepository;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\HasLifecycleCallbacks;
use Doctrine\ORM\Mapping\JoinColumn;
use Doctrine\ORM\Mapping\ManyToOne;
use Doctrine\ORM\Mapping\UniqueConstraint;

/**
 * One member's agree/disagree response to a comment. The member is kept so a member can change the reaction and so
 * the database can limit each member to one reaction per comment; only counts are shown in the thread.
 */
#[Entity(repositoryClass: MeetingDocumentCommentReactionRepository::class)]
#[HasLifecycleCallbacks]
#[UniqueConstraint(
    name: 'meeting_document_comment_reaction_uniq',
    columns: [
        'comment_id',
        'member_lidnr',
    ],
)]
class MeetingDocumentCommentReaction
{
    use IdentifiableTrait;
    use TimestampableTrait;

    #[ManyToOne(
        targetEntity: MeetingDocumentComment::class,
        inversedBy: 'reactions',
    )]
    #[JoinColumn(
        name: 'comment_id',
        referencedColumnName: 'id',
        nullable: false,
        onDelete: 'CASCADE',
    )]
    public MeetingDocumentComment $comment;

    #[ManyToOne(targetEntity: Member::class)]
    #[JoinColumn(
        name: 'member_lidnr',
        referencedColumnName: 'lidnr',
        nullable: true,
        onDelete: 'SET NULL',
    )]
    public ?Member $member = null;

    #[Column(
        type: Types::STRING,
        length: 16,
        enumType: MeetingDocumentCommentReactionType::class,
    )]
    public MeetingDocumentCommentReactionType $type;

    /**
     * @return array{
     *     commentId: ?int,
     *     type: string,
     *     createdAt: string,
     * }
     */
    public function toGdprArray(): array
    {
        return [
            'commentId' => $this->comment->id,
            'type' => $this->type->value,
            'createdAt' => $this->getCreatedAt()->format(DateTimeInterface::ATOM),
        ];
    }
}
