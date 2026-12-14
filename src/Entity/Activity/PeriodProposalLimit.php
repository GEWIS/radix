<?php

declare(strict_types=1);

namespace App\Entity\Activity;

use App\Entity\Application\Traits\IdentifiableTrait;
use App\Entity\Association\Body;
use App\Repository\Activity\PeriodProposalLimitRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\JoinColumn;
use Doctrine\ORM\Mapping\ManyToOne;
use Doctrine\ORM\Mapping\UniqueConstraint;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;

/**
 * A one-off exception to how many activities one body may propose, for a single option period.
 *
 * Takes precedence over the body's standing {@see ProposalLimit} and the period's own default. Like the standing
 * limit, rows exist only where the board wants something different; nothing is generated when a period is opened.
 *
 * This is a separate entity rather than a nullable period on {@see ProposalLimit} because NULLs are distinct in a
 * unique index, so a single `UNIQUE (body_id, period_id)` would accept two standing rows for the same body. Two
 * tables, two plain constraints, no invariant that only holds if everybody remembers it.
 */
#[Entity(repositoryClass: PeriodProposalLimitRepository::class)]
#[UniqueConstraint(
    fields: [
        'period',
        'body',
    ],
)]
#[UniqueEntity(
    fields: [
        'period',
        'body',
    ],
    message: 'This body already has a limit for this period.',
)]
class PeriodProposalLimit
{
    use IdentifiableTrait;

    #[ManyToOne(targetEntity: OptionPeriod::class)]
    #[JoinColumn(
        referencedColumnName: 'id',
        nullable: false,
    )]
    public OptionPeriod $period;

    #[ManyToOne(targetEntity: Body::class)]
    #[JoinColumn(
        referencedColumnName: 'id',
        nullable: false,
    )]
    public Body $body;

    /**
     * How many activities this body may propose in this period. Zero is a real value, deliberately written down.
     */
    #[Column(type: Types::INTEGER)]
    public int $maxProposals;
}
