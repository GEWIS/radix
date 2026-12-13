<?php

declare(strict_types=1);

namespace App\Entity\Association;

use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\HasLifecycleCallbacks;
use Doctrine\ORM\Mapping\JoinColumn;
use Doctrine\ORM\Mapping\ManyToOne;

/**
 * One uploaded file of a {@see MeetingDocument}.
 */
#[Entity]
#[HasLifecycleCallbacks]
class MeetingDocumentVersion extends AbstractDocumentVersion
{
    #[ManyToOne(
        targetEntity: MeetingDocument::class,
        inversedBy: 'versions',
    )]
    #[JoinColumn(
        name: 'document_id',
        nullable: false,
    )]
    public private(set) MeetingDocument $document;

    public function setDocument(MeetingDocument $document): void
    {
        $document->addVersion($this);
        $this->document = $document;
    }
}
