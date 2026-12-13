<?php

declare(strict_types=1);

namespace App\Entity\Register\SubDecision\Financial;

use App\Entity\Application\Enums\AppLanguages;
use App\Entity\Application\Traits\FormattableDateTrait;
use App\Entity\Register\Member;
use App\Entity\Register\NamesMember;
use App\Entity\Register\SubDecision;
use App\Entity\Register\Traits\MemberAwareTrait;
use App\Repository\Register\SubDecision\Financial\BudgetRepository;
use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Entity;
use Override;
use Symfony\Contracts\Translation\TranslatorInterface;

#[Entity(repositoryClass: BudgetRepository::class)]
class Budget extends SubDecision implements NamesMember
{
    use FormattableDateTrait;
    use MemberAwareTrait;

    /**
     * Name of the budget.
     */
    #[Column(type: Types::STRING)]
    public string $name;

    /**
     * Version of the budget.
     */
    #[Column(
        type: Types::STRING,
        length: 32,
    )]
    public string $version;

    /**
     * Date of the budget.
     */
    #[Column(type: Types::DATE_IMMUTABLE)]
    public DateTimeImmutable $date;

    /**
     * If the budget was approved.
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
     *
     * NOTE: Before BV 1209, there are 147 BVs that have "unknown" ("onbekend" or "?") authors for budgets and
     * financial statements, even in the minutes of those meetings, so allow `null` to be returned here.
     *
     * @psalm-ignore-nullable-return
     */
    public function getMember(): ?Member
    {
        return $this->member;
    }

    #[Override]
    protected function getTranslatedTemplate(
        TranslatorInterface $translator,
        AppLanguages $language,
    ): string {
        return $translator->trans(
            'De begroting %NAME% van %AUTHOR%, versie %VERSION% van %DATE% wordt %APPROVAL%%CHANGES%.',
            locale: $language->getLangParam(),
        );
    }

    #[Override]
    public function getTranslatedContent(
        TranslatorInterface $translator,
        AppLanguages $language,
    ): string {
        $replacements = [
            '%NAME%' => $this->name,
            '%AUTHOR%' => $this->getMember()?->getFullName()
                ?? $translator->trans(
                    'onbekend',
                    locale: $language->getLangParam(),
                ),
            '%VERSION%' => $this->version,
            '%DATE%' => $this->formatDate(
                $this->date,
                $language,
            ),
            '%APPROVAL%' => $this->approval
                ? $translator->trans(
                    'goedgekeurd',
                    locale: $language->getLangParam(),
                )
                : $translator->trans(
                    'afgekeurd',
                    locale: $language->getLangParam(),
                ),
            '%CHANGES%' => $this->approval && $this->changes
                ? $translator->trans(
                    ' met genoemde wijzigingen',
                    locale: $language->getLangParam(),
                )
                : '',
        ];

        return $this->replaceContentPlaceholders(
            $this->getTranslatedTemplate(
                $translator,
                $language,
            ),
            $replacements,
        );
    }
}
