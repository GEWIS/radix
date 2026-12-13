<?php

declare(strict_types=1);

namespace App\Entity\Activity;

use App\Entity\Activity\Enums\SignupFieldTypes;
use App\Entity\Application\Enums\Languages;
use App\Entity\Application\Traits\IdentifiableTrait;
use App\Repository\Activity\SignupFieldValueRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\JoinColumn;
use Doctrine\ORM\Mapping\ManyToOne;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * @phpstan-import-type SignupOptionGdprArrayType from SignupOption as ImportedSignupOptionGdprArrayType
 * @phpstan-type SignupFieldValueGdprArrayType = array{
 *     id: ?int,
 *     value: ?string,
 *     option: ?ImportedSignupOptionGdprArrayType,
 * }
 */
#[Entity(repositoryClass: SignupFieldValueRepository::class)]
class SignupFieldValue
{
    use IdentifiableTrait;

    #[ManyToOne(targetEntity: SignupField::class)]
    #[JoinColumn(
        name: 'field_id',
        referencedColumnName: 'id',
        nullable: false,
    )]
    public SignupField $field;

    /**
     * An answer is part of the sign-up and never outlives it, which the ORM cascade on the owning collection already
     * enforces; the database enforces it too, so that a sign-up removed by the database (as happens when the member
     * behind it is taken out of the register) does not fail on its own answers.
     */
    #[ManyToOne(
        targetEntity: Signup::class,
        inversedBy: 'fieldValues',
    )]
    #[JoinColumn(
        name: 'signup_id',
        referencedColumnName: 'id',
        nullable: false,
        onDelete: 'CASCADE',
    )]
    public Signup $signup;

    /**
     * The value of the field, as opposed to the chosen {@see $option}.
     */
    #[Column(
        type: Types::STRING,
        nullable: true,
    )]
    public ?string $value = null;

    #[ManyToOne(targetEntity: SignupOption::class)]
    #[JoinColumn(
        name: 'option_id',
        referencedColumnName: 'id',
    )]
    public ?SignupOption $option = null;

    /**
     * The human-readable, localised value for display: yes/no answers are translated, choice answers resolve to the
     * option's localised text, everything else is the raw string.
     */
    public function displayValue(
        TranslatorInterface $translator,
        Languages $language,
    ): string {
        return match ($this->field->type) {
            SignupFieldTypes::YesNo => null === $this->value
                ? ''
                : $translator->trans($this->value),
            SignupFieldTypes::Choice => $this->option?->value->getText($language) ?? '',
            default => $this->value ?? '',
        };
    }

    /**
     * @return SignupFieldValueGdprArrayType
     */
    public function toGdprArray(): array
    {
        return [
            'id' => $this->id,
            'value' => $this->value,
            'option' => $this->option?->toGdprArray(),
        ];
    }
}
