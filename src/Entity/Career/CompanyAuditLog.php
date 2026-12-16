<?php

declare(strict_types=1);

namespace App\Entity\Career;

use App\Entity\Application\Traits\IdentifiableTrait;
use App\Entity\Career\Enums\CompanyAuditVerbs;
use App\Entity\User\User as UserModel;
use App\Repository\Career\CompanyAuditLogRepository;
use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\Index;
use Doctrine\ORM\Mapping\JoinColumn;
use Doctrine\ORM\Mapping\ManyToOne;

/**
 * One entry of a company's administrative timeline: which packages changed, what happened to the banner. The actor
 * is the board or C4 member who acted.
 */
#[Entity(repositoryClass: CompanyAuditLogRepository::class)]
#[Index(
    name: 'company_audit_log_created_idx',
    columns: ['createdAt'],
)]
class CompanyAuditLog
{
    use IdentifiableTrait;

    #[ManyToOne(targetEntity: Company::class)]
    #[JoinColumn(
        nullable: false,
        onDelete: 'CASCADE',
    )]
    public Company $company;

    /**
     * The board or C4 member who acted, null for something the system did on its own.
     */
    #[ManyToOne(targetEntity: UserModel::class)]
    #[JoinColumn(
        name: 'actor',
        referencedColumnName: 'lidnr',
        nullable: true,
        onDelete: 'SET NULL',
    )]
    public ?UserModel $actor = null;

    #[Column(type: Types::ENUM)]
    public CompanyAuditVerbs $verb;

    /**
     * What the action applied to, e.g. the address invited or the type of package. Empty for verbs that need nothing
     * beyond themselves.
     */
    #[Column(type: Types::STRING)]
    public string $detail = '';

    #[Column(type: Types::DATETIME_IMMUTABLE)]
    public private(set) DateTimeImmutable $createdAt;

    public function __construct()
    {
        $this->createdAt = new DateTimeImmutable();
    }

    /**
     * A human-readable name for the actor, or null when the system acted on its own.
     */
    public function getActorDisplayName(): ?string
    {
        return $this->actor?->getDisplayName();
    }
}
