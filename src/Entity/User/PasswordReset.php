<?php

declare(strict_types=1);

namespace App\Entity\User;

use App\Entity\Application\Traits\SelectorTokenTrait;
use App\Entity\Application\Traits\TempHashTrait;
use App\Entity\Association\Member;
use App\Repository\User\PasswordResetRepository;
use DateTimeImmutable;
use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\GeneratedValue;
use Doctrine\ORM\Mapping\Id;
use Doctrine\ORM\Mapping\Index;
use Doctrine\ORM\Mapping\JoinColumn;
use Doctrine\ORM\Mapping\ManyToOne;

#[Entity(repositoryClass: PasswordResetRepository::class)]
#[Index(
    columns: ['selector'],
    name: 'IDX_password_reset_selector',
)]
#[Index(
    columns: ['tempHash'],
    name: 'IDX_password_reset_temp_hash',
)]
class PasswordReset
{
    use SelectorTokenTrait;
    use TempHashTrait;

    #[Id]
    #[GeneratedValue]
    #[Column]
    public private(set) ?int $id = null;

    #[ManyToOne(targetEntity: Member::class)]
    #[JoinColumn(
        name: 'lidnr',
        referencedColumnName: 'lidnr',
        nullable: true,
        onDelete: 'CASCADE',
    )]
    public private(set) ?Member $member = null;

    public function __construct(
        DateTimeImmutable $expiresAt,
        string $selector,
        string $hashedToken,
        Member $member,
    ) {
        $this->expiresAt = $expiresAt;
        $this->selector = $selector;
        $this->hashedToken = $hashedToken;
        $this->member = $member;
    }
}
