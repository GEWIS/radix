<?php

declare(strict_types=1);

namespace App\Entity\Application;

use App\Entity\Application\Traits\IdentifiableTrait;
use App\Entity\Application\Traits\TimestampableTrait;
use App\Entity\User\User as UserModel;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\JoinColumn;
use Doctrine\ORM\Mapping\ManyToOne;
use Doctrine\ORM\Mapping\MappedSuperclass;

/**
 * One message in the review discussion thread attached to a single revision (board <-> author back-and-forth, e.g.
 * the feedback accompanying a "changes requested" or "rejected" decision).
 *
 * The author is the authenticated principal who wrote it: a member's {@see UserModel} account.
 *
 * Concrete subclasses MUST declare the typed `revision` association for their own revision table, and MUST also declare
 * {@see \Doctrine\ORM\Mapping\HasLifecycleCallbacks} for the timestamp callbacks from {@see TimestampableTrait}.
 */
#[MappedSuperclass]
abstract class AbstractRevisionComment
{
    use IdentifiableTrait;
    use TimestampableTrait;

    /**
     * The user (a member's account) who wrote this comment. Set to null when the account goes: the thread is the
     * record of what was asked and answered during review, and it has to stay readable without the person who wrote
     * it.
     */
    #[ManyToOne(targetEntity: UserModel::class)]
    #[JoinColumn(
        referencedColumnName: 'lidnr',
        nullable: true,
        onDelete: 'SET NULL',
    )]
    public ?UserModel $author = null;

    #[Column(type: Types::TEXT)]
    public string $body;

    /**
     * A human-readable name for the author of this comment.
     */
    public function getAuthorDisplayName(): string
    {
        return $this->author?->getDisplayName()
            ?? '';
    }

    /**
     * The revision this comment belongs to.
     */
    abstract public function getRevision(): RevisionInterface;

    /**
     * Bind a freshly constructed comment to the revision it belongs to, so code that works across domains can start a
     * thread entry without knowing the concrete types. Subclasses reject a revision of another domain, the way
     * {@see RevisableInterface::markRevisionLive()} does.
     */
    abstract public function attachTo(RevisionInterface $revision): void;
}
