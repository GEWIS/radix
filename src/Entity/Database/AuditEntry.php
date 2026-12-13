<?php

declare(strict_types=1);

namespace App\Entity\Database;

use App\Entity\Application\Traits\TimestampableTrait;
use App\Repository\Database\AuditEntryRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\DiscriminatorColumn;
use Doctrine\ORM\Mapping\DiscriminatorMap;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\GeneratedValue;
use Doctrine\ORM\Mapping\HasLifecycleCallbacks;
use Doctrine\ORM\Mapping\Id;
use Doctrine\ORM\Mapping\InheritanceType;
use Doctrine\ORM\Mapping\JoinColumn;
use Doctrine\ORM\Mapping\ManyToOne;
use LogicException;
use UnexpectedValueException;

use function strip_tags;

/**
 * Abstract audit log entry.
 */
#[Entity(repositoryClass: AuditEntryRepository::class)]
#[HasLifecycleCallbacks]
#[InheritanceType('SINGLE_TABLE')]
#[DiscriminatorColumn(
    name: 'type',
    type: Types::STRING,
)]
#[DiscriminatorMap(
    value: [
        'mailing_list_membership' => AuditMailingListMembership::class,
        'note' => AuditNote::class,
        'renewal' => AuditRenewal::class,
    ],
)]
abstract class AuditEntry
{
    use TimestampableTrait;

    /**
     * Whether entries of this type are immutable.
     *
     * Protected so child classes can override it, since isDeletable() reads it.
     */
    protected const bool IMMUTABLE = true;

    /**
     * Entry ID.
     */
    #[Id]
    #[Column(type: Types::INTEGER)]
    #[GeneratedValue(strategy: 'AUTO')]
    private ?int $id = null;

    /**
     * The member who made the entry.
     *
     * A member rather than an account: the register is administered by the member who has the function, and an
     * entry records who performed the action rather than which login they used. Emptied rather than removed when
     * that member is deleted, because what was done still happened.
     */
    #[ManyToOne(targetEntity: Member::class)]
    #[JoinColumn(
        name: 'member_lidnr',
        referencedColumnName: 'lidnr',
        onDelete: 'set null',
        nullable: true,
    )]
    public ?Member $user = null;

    /**
     * The member this entry is linked to, if any.
     */
    #[ManyToOne(
        targetEntity: Member::class,
        inversedBy: 'auditEntries',
    )]
    #[JoinColumn(
        name: 'member',
        referencedColumnName: 'lidnr',
        onDelete: 'cascade',
        nullable: true,
    )]
    public private(set) ?Member $member = null;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function setId(int $id): void
    {
        $this->id = $id;
    }

    /**
     * The number of the member who made the entry, or null once that member is gone.
     *
     * A number rather than a name: it is what the register is searched and referred to by, it does not change when a
     * member's name changes, and it still records who performed the action after that member has been deleted.
     */
    public function getUserLidnr(): ?int
    {
        return $this->user?->lidnr;
    }

    public function setMember(Member $member): void
    {
        if (
            null !== $this->member
            && $this->member !== $member
        ) {
            throw new LogicException('Must not link an audit entry to another object after creation');
        }

        $this->member = $member;
    }

    /**
     * The constructor cannot require a link, so this asserts that at least one linkable object is set;
     * currently only the member.
     */
    public function assertValid(): void
    {
        if (null === $this->member) {
            throw new UnexpectedValueException(
                'Asserting that object of type ' .
                $this::class .
                ' is linked to at least one object.',
            );
        }
    }

    /**
     * Get a textual representation of this audit entry.
     *
     * The first element is the body, which after translation is supplied as an argument to sprintf.
     *
     * @return array{bodyPlain: string, bodyFormatted: string, arguments: array<string>}
     */
    final public function getStringPlain(): array
    {
        return [
            'bodyPlain' => $this->getStringBodyPlain(),
            'bodyFormatted' => $this->getStringBodyFormatted(),
            'arguments' => $this->getStringArguments(),
        ];
    }

    /**
     * Whether this entry type can be edited.
     */
    final public function isEditable(): bool
    {
        return false;
    }

    /**
     * Whether this entry type can be removed
     */
    final public function isDeletable(): bool
    {
        // phpcs:ignore SlevomatCodingStandard.Classes.DisallowLateStaticBindingForConstants.DisallowedLateStaticBindingForConstant -- intentionally overridable
        return !static::IMMUTABLE;
    }

    /**
     * Get the string body; currently the same for all types, but this may change.
     */
    private function getStringBodyPlain(): string
    {
        return strip_tags($this->getStringBodyFormatted());
    }

    abstract protected function getStringBodyFormatted(): string;

    /**
     * @return array<string>
     */
    abstract protected function getStringArguments(): array;
}
