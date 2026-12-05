<?php

declare(strict_types=1);

namespace App\Entity\Decision;

use App\Entity\Application\Traits\IdentifiableTrait;
use App\Entity\Decision\Enums\MeetingDocumentTag;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\JoinColumn;
use Doctrine\ORM\Mapping\ManyToOne;
use Doctrine\ORM\Mapping\UniqueConstraint;

/**
 * One tag on one meeting's appearance of a document. The join entity keeps the set constrained by the database: a
 * document cannot have the same tag twice.
 */
#[Entity]
#[UniqueConstraint(
    name: 'meeting_document_tag_assignment_uniq',
    columns: [
        'document_id',
        'tag',
    ],
)]
class MeetingDocumentTagAssignment
{
    use IdentifiableTrait;

    #[ManyToOne(
        targetEntity: MeetingDocument::class,
        inversedBy: 'tagAssignments',
    )]
    #[JoinColumn(
        name: 'document_id',
        referencedColumnName: 'id',
        nullable: false,
        onDelete: 'CASCADE',
    )]
    public private(set) MeetingDocument $document;

    #[Column(
        type: Types::STRING,
        length: 16,
        enumType: MeetingDocumentTag::class,
    )]
    public MeetingDocumentTag $tag;

    public function setDocument(MeetingDocument $document): void
    {
        $document->addTagAssignment($this);
        $this->document = $document;
    }
}
