<?php

declare(strict_types=1);

namespace App\Entity\Association\SubDecision;

use App\Doctrine\Query\Queryable;
use App\Entity\Association\Member;
use App\Entity\Association\SubDecision;
use App\Entity\Association\Traits\MemberAwareTrait;
use App\Entity\Register\Enums\BodyTypes;
use App\Repository\Association\SubDecision\BodyRegulationRepository;
use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Entity;

use function assert;

#[Entity(repositoryClass: BodyRegulationRepository::class)]
#[Queryable]
class BodyRegulation extends SubDecision
{
    use MemberAwareTrait;

    /**
     * Abbreviation of the body.
     */
    #[Column(type: Types::STRING)]
    public string $abbr;

    /**
     * Type of the body.
     */
    #[Column(
        type: Types::STRING,
        name: 'bodyType',
        enumType: BodyTypes::class,
    )]
    private BodyTypes $bodyType;

    /**
     * Version of the regulation.
     */
    #[Column(
        type: Types::STRING,
        length: 32,
    )]
    public string $version;

    /**
     * Date of the regulation.
     */
    #[Column(type: Types::DATE_IMMUTABLE)]
    public DateTimeImmutable $date;

    /**
     * If the regulation was approved.
     */
    #[Column(type: Types::BOOLEAN)]
    public bool $approval;

    /**
     * If there were changes made.
     */
    #[Column(type: Types::BOOLEAN)]
    public bool $changes;

    /**
     * Get the member.
     */
    public function getMember(): Member
    {
        // The trait keeps the association nullable for mapping reasons; this sub-decision always names a member.
        assert(null !== $this->member);

        return $this->member;
    }

    /**
     * Set the body type
     */
    public function setBodyType(BodyTypes $bodyType): void
    {
        $this->bodyType = $bodyType;
    }
}
