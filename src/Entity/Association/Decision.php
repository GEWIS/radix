<?php

declare(strict_types=1);

namespace App\Entity\Association;

use App\Doctrine\Query\Queryable;
use App\Entity\Association\SubDecision\Annulment;
use App\Entity\Register\Enums\MeetingTypes;
use App\Repository\Association\DecisionRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\Id;
use Doctrine\ORM\Mapping\JoinColumn;
use Doctrine\ORM\Mapping\ManyToOne;
use Doctrine\ORM\Mapping\OneToMany;
use Doctrine\ORM\Mapping\OneToOne;
use Doctrine\ORM\Mapping\OrderBy;
use SortDirection;

/**
 * Decision model.
 */
#[Entity(repositoryClass: DecisionRepository::class)]
#[Queryable]
class Decision
{
    /**
     * Meeting.
     */
    #[ManyToOne(
        targetEntity: Meeting::class,
        inversedBy: 'decisions',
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
     * Meeting type.
     *
     * Part of the primary key identifying the meeting.
     */
    #[Id]
    #[Column(type: Types::ENUM)]
    private MeetingTypes $meeting_type;

    /**
     * Meeting number.
     *
     * Part of the primary key identifying the meeting.
     */
    #[Id]
    #[Column(type: Types::INTEGER)]
    private int $meeting_number;

    /**
     * Point in the meeting in which the decision was made.
     */
    #[Id]
    #[Column(type: Types::INTEGER)]
    public int $point;

    /**
     * Decision number.
     */
    #[Id]
    #[Column(type: Types::INTEGER)]
    public int $number;

    /**
     * Content in Dutch.
     *
     * Generated from subdecisions.
     */
    #[Column(type: Types::TEXT)]
    public string $contentNL;

    /**
     * Content in English.
     *
     * Generated from subdecisions.
     */
    #[Column(type: Types::TEXT)]
    public string $contentEN;

    /**
     * Subdecisions.
     *
     * @var Collection<array-key, SubDecision>
     */
    #[OneToMany(
        targetEntity: SubDecision::class,
        mappedBy: 'decision',
        cascade: [
            'persist',
            'remove',
        ],
    )]
    #[OrderBy(value: ['sequence' => SortDirection::Ascending])]
    private Collection $subdecisions;

    /**
     * The decision this one is the counterpart of.
     *
     * A virtual meeting puts on the record something a real meeting decided, most often an organ membership that
     * started or ended on a date of its own. Naming that decision here keeps the register and search from showing
     * the two as separate decisions. The reference is set from the virtual meeting, so neither decision has to be on
     * the record before the other; null when there is no counterpart.
     */
    #[ManyToOne(
        targetEntity: self::class,
        inversedBy: 'virtualCounterparts',
    )]
    #[JoinColumn(
        name: 'c_meeting_type',
        referencedColumnName: 'meeting_type',
    )]
    #[JoinColumn(
        name: 'c_meeting_number',
        referencedColumnName: 'meeting_number',
    )]
    #[JoinColumn(
        name: 'c_point',
        referencedColumnName: 'point',
    )]
    #[JoinColumn(
        name: 'c_number',
        referencedColumnName: 'number',
    )]
    public ?Decision $counterpart = null;

    /**
     * The virtual decisions that are this one's counterpart.
     *
     * The reference is declared on the virtual decision, because one decision can be given more than one (an
     * installation decided once and recorded twice, for two dates of its own).
     *
     * @var Collection<array-key, Decision>
     */
    #[OneToMany(
        targetEntity: self::class,
        mappedBy: 'counterpart',
    )]
    private Collection $virtualCounterparts;

    /**
     * Annulled by.
     */
    #[OneToOne(
        targetEntity: Annulment::class,
        mappedBy: 'target',
    )]
    public private(set) ?Annulment $annulledBy = null;

    /**
     * A decision that was just made has no counterpart either way; Doctrine fills both in for one that was loaded.
     * Only `virtualCounterparts` is initialised here, because {@see self::setMeeting()} owns the other collection and
     * deliberately empties it.
     */
    public function __construct()
    {
        $this->virtualCounterparts = new ArrayCollection();
    }

    /**
     * Set the meeting.
     */
    public function setMeeting(Meeting $meeting): void
    {
        $this->subdecisions = new ArrayCollection();

        $meeting->addDecision($this);
        $this->meeting_type = $meeting->type;
        $this->meeting_number = $meeting->number;
        $this->meeting = $meeting;
    }

    /**
     * Get the meeting type.
     */
    public function getMeetingType(): MeetingTypes
    {
        return $this->meeting_type;
    }

    /**
     * Get the meeting number.
     */
    public function getMeetingNumber(): int
    {
        return $this->meeting_number;
    }

    /**
     * The decision text for a locale. English content has only been recorded for recent decisions, so older ones
     * fall back to the Dutch text.
     */
    public function getLocalisedContent(string $locale): string
    {
        if (
            'en' === $locale
            && '' !== $this->contentEN
        ) {
            return $this->contentEN;
        }

        return $this->contentNL;
    }

    /**
     * Get the subdecisions.
     *
     * @return Collection<array-key, SubDecision>
     */
    public function getSubdecisions(): Collection
    {
        return $this->subdecisions;
    }

    /**
     * Add a subdecision.
     */
    public function addSubdecision(SubDecision $subdecision): void
    {
        $this->subdecisions[] = $subdecision;
    }

    /**
     * Add multiple subdecisions.
     *
     * @param SubDecision[] $subdecisions
     */
    public function addSubdecisions(array $subdecisions): void
    {
        foreach ($subdecisions as $subdecision) {
            $this->addSubdecision($subdecision);
        }
    }

    /**
     * Get the virtual decisions that are this one's counterpart.
     *
     * @return Collection<array-key, Decision>
     */
    public function getVirtualCounterparts(): Collection
    {
        return $this->virtualCounterparts;
    }

    /**
     * Check if this decision is annulled by another decision.
     */
    public function isAnnulled(): bool
    {
        return null !== $this->annulledBy;
    }
}
