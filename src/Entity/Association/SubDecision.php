<?php

declare(strict_types=1);

namespace App\Entity\Association;

use App\Doctrine\Query\Queryable;
use App\Entity\Association\SubDecision\Abrogation;
use App\Entity\Association\SubDecision\Annulment;
use App\Entity\Association\SubDecision\Board\Candidacy as BoardCandidacy;
use App\Entity\Association\SubDecision\Board\Candidate as BoardCandidate;
use App\Entity\Association\SubDecision\Board\Discharge as BoardDischarge;
use App\Entity\Association\SubDecision\Board\Installation as BoardInstallation;
use App\Entity\Association\SubDecision\Board\Release as BoardRelease;
use App\Entity\Association\SubDecision\Continuation;
use App\Entity\Association\SubDecision\Discharge;
use App\Entity\Association\SubDecision\Financial\Budget;
use App\Entity\Association\SubDecision\Financial\Statement;
use App\Entity\Association\SubDecision\Foundation;
use App\Entity\Association\SubDecision\FoundationReference;
use App\Entity\Association\SubDecision\Installation;
use App\Entity\Association\SubDecision\Key\Granting as KeyGranting;
use App\Entity\Association\SubDecision\Key\Withdrawal as KeyWithdrawal;
use App\Entity\Association\SubDecision\Member\Suspension as MemberSuspension;
use App\Entity\Association\SubDecision\Member\Warning as MemberWarning;
use App\Entity\Association\SubDecision\Minutes;
use App\Entity\Association\SubDecision\OrganRegulation;
use App\Entity\Association\SubDecision\Other;
use App\Entity\Association\SubDecision\Reappointment;
use App\Entity\Register\Enums\MeetingTypes;
use App\Repository\Association\SubDecisionRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\DiscriminatorColumn;
use Doctrine\ORM\Mapping\DiscriminatorMap;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\Id;
use Doctrine\ORM\Mapping\InheritanceType;
use Doctrine\ORM\Mapping\JoinColumn;
use Doctrine\ORM\Mapping\ManyToOne;

/**
 * SubDecision model.
 *
 * @phpstan-type SubDecisionGdprArrayType = array{
 *     meeting_type: string,
 *     meeting_number: int,
 *     decision_point: int,
 *     decision_number: int,
 *     subdecision_sequence: int,
 *     contentNL: string,
 *     contentEN: string,
 *     ...<string, mixed>,
 * }
 */
#[Entity(repositoryClass: SubDecisionRepository::class)]
#[InheritanceType(value: 'SINGLE_TABLE')]
#[DiscriminatorColumn(
    name: 'type',
    type: Types::STRING,
)]
#[DiscriminatorMap(
    value: [
        'organ_regulation' => OrganRegulation::class,
        'foundation' => Foundation::class,
        'abrogation' => Abrogation::class,
        'continuation' => Continuation::class,
        'installation' => Installation::class,
        'reappointment' => Reappointment::class,
        'discharge' => Discharge::class,
        'financial_budget' => Budget::class,
        'financial_statement' => Statement::class,
        'other' => Other::class,
        'annulment' => Annulment::class,
        'minutes' => Minutes::class,
        'board_installation' => BoardInstallation::class,
        'board_release' => BoardRelease::class,
        'board_discharge' => BoardDischarge::class,
        'board_candidacy' => BoardCandidacy::class,
        'board_candidate' => BoardCandidate::class,
        'foundationreference' => FoundationReference::class,
        'key_granting' => KeyGranting::class,
        'key_withdraw' => KeyWithdrawal::class,
        'member_warning' => MemberWarning::class,
        'member_suspension' => MemberSuspension::class,
    ],
)]
#[Queryable]
abstract class SubDecision
{
    /**
     * Decision.
     */
    #[ManyToOne(
        targetEntity: Decision::class,
        inversedBy: 'subdecisions',
    )]
    #[JoinColumn(
        name: 'meeting_type',
        referencedColumnName: 'meeting_type',
    )]
    #[JoinColumn(
        name: 'meeting_number',
        referencedColumnName: 'meeting_number',
    )]
    #[JoinColumn(
        name: 'decision_point',
        referencedColumnName: 'point',
    )]
    #[JoinColumn(
        name: 'decision_number',
        referencedColumnName: 'number',
    )]
    public private(set) Decision $decision;

    /**
     * Meeting type.
     *
     * Part of the primary key identifying the decision.
     */
    #[Id]
    #[Column(type: Types::ENUM)]
    private MeetingTypes $meeting_type;

    /**
     * Meeting number.
     *
     * Part of the primary key identifying the decision.
     */
    #[Id]
    #[Column(type: Types::INTEGER)]
    private int $meeting_number;

    /**
     * Decision point.
     *
     * Part of the primary key identifying the decision.
     */
    #[Id]
    #[Column(type: Types::INTEGER)]
    private int $decision_point;

    /**
     * Decision number.
     *
     * Part of the primary key identifying the decision.
     */
    #[Id]
    #[Column(type: Types::INTEGER)]
    private int $decision_number;

    /**
     * Sub decision sequence number.
     */
    #[Id]
    #[Column(type: Types::INTEGER)]
    public int $sequence;

    /**
     * Content in Dutch.
     */
    #[Column(type: Types::TEXT)]
    public string $contentNL;

    /**
     * Content in English.
     */
    #[Column(type: Types::TEXT)]
    public string $contentEN;

    /**
     * Set the decision.
     */
    public function setDecision(Decision $decision): void
    {
        $decision->addSubdecision($this);
        $this->meeting_type = $decision->getMeetingType();
        $this->meeting_number = $decision->getMeetingNumber();
        $this->decision_point = $decision->point;
        $this->decision_number = $decision->number;
        $this->decision = $decision;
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
     * Get the decision point number.
     */
    public function getDecisionPoint(): int
    {
        return $this->decision_point;
    }

    /**
     * Get the decision number.
     */
    public function getDecisionNumber(): int
    {
        return $this->decision_number;
    }

    /**
     * @return SubDecisionGdprArrayType
     */
    public function toGdprArray(): array
    {
        return [
            'meeting_type' => $this->getMeetingType()->value,
            'meeting_number' => $this->getMeetingNumber(),
            'decision_point' => $this->getDecisionPoint(),
            'decision_number' => $this->getDecisionNumber(),
            'subdecision_sequence' => $this->sequence,
            'contentNL' => $this->contentNL,
            'contentEN' => $this->contentEN,
        ];
    }
}
