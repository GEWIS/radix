<?php

declare(strict_types=1);

namespace App\Entity\Association\SubDecision;

use App\Doctrine\Query\Queryable;
use App\Entity\Association\Body;
use App\Entity\Association\SubDecision;
use App\Entity\Register\Enums\BodyTypes;
use App\Entity\Register\Enums\MeetingTypes;
use App\Repository\Association\SubDecision\FoundationRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\OneToMany;
use Doctrine\ORM\Mapping\OneToOne;

use function sprintf;

/**
 * Foundation of a body.
 */
#[Entity(repositoryClass: FoundationRepository::class)]
#[Queryable]
class Foundation extends SubDecision
{
    /**
     * Abbreviation (only for when bodies are created).
     */
    #[Column(type: Types::STRING)]
    public string $abbr;

    /**
     * Name (only for when bodies are created).
     */
    #[Column(type: Types::STRING)]
    public string $name;

    /**
     * Purpose (only for when bodies are created).
     */
    #[Column(
        type: Types::STRING,
        nullable: true,
    )]
    public ?string $purpose = null;

    /**
     * Type of the body.
     */
    #[Column(
        type: Types::STRING,
        name: 'bodyType',
        enumType: BodyTypes::class,
    )]
    public BodyTypes $bodyType;

    /**
     * References from other subdecisions to this body.
     *
     * @var Collection<array-key, FoundationReference>
     */
    #[OneToMany(
        targetEntity: FoundationReference::class,
        mappedBy: 'foundation',
    )]
    private Collection $references;

    /**
     * Body entry for this body.
     */
    #[OneToOne(
        targetEntity: Body::class,
        mappedBy: 'foundation',
    )]
    final public Body $body;

    public function __construct()
    {
        $this->references = new ArrayCollection();
    }

    /**
     * Get the references.
     *
     * @return Collection<array-key, FoundationReference>
     */
    public function getReferences(): Collection
    {
        return $this->references;
    }

    /**
     * Clears what was derived from this subdecision, because it no longer exists.
     *
     * Leaves the property uninitialised again, which is how the rest of the code recognises that there is nothing.
     */
    public function clearBody(): void
    {
        unset($this->body);
    }

    /**
     * Get a unique identifier for this foundation. It is used to distinguish between bodies that share the same name
     * but are actually distinct.
     */
    public function getHash(): string
    {
        return self::hashFor(
            $this->getMeetingType()->value,
            $this->getMeetingNumber(),
            $this->getDecisionPoint(),
            $this->getDecisionNumber(),
            $this->sequence,
        );
    }

    /**
     * The identifier for parts held outside this entity. The register's own subdecision renders the
     * same composite key with a space instead of the hyphen, so code holding register values and
     * needing the projection's form renders it here and nowhere else.
     */
    public static function hashFor(
        string $meetingType,
        int $meetingNumber,
        int $decisionPoint,
        int $decisionNumber,
        int $sequence,
    ): string {
        return sprintf(
            '%s-%d.%d.%d.%d',
            $meetingType,
            $meetingNumber,
            $decisionPoint,
            $decisionNumber,
            $sequence,
        );
    }

    /**
     * Get an array with all information.
     *
     * Mostly useful for JSON.
     *
     * @return array{
     *     meeting_type: MeetingTypes,
     *     meeting_number: int,
     *     decision_point: int,
     *     decision_number: int,
     *     subdecision_sequence: int,
     *     abbr: string,
     *     name: string,
     *     bodytype: BodyTypes,
     * }
     */
    public function toArray(): array
    {
        $decision = $this->decision;

        return [
            'meeting_type' => $decision->meeting->type,
            'meeting_number' => $decision->meeting->number,
            'decision_point' => $decision->point,
            'decision_number' => $decision->number,
            'subdecision_sequence' => $this->sequence,
            'abbr' => $this->abbr,
            'name' => $this->name,
            'bodytype' => $this->bodyType,
        ];
    }
}
