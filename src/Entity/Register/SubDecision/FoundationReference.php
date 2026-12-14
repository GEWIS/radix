<?php

declare(strict_types=1);

namespace App\Entity\Register\SubDecision;

use App\Entity\Application\Enums\AppLanguages;
use App\Entity\Register\SubDecision;
use App\Repository\Register\SubDecision\FoundationReferenceRepository;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\JoinColumn;
use Doctrine\ORM\Mapping\ManyToOne;
use Override;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Reference to organ foundation.
 *
 * This should not be used directly; it is in the inheritance map only to be
 * usable as a mappable entity.
 */
#[Entity(repositoryClass: FoundationReferenceRepository::class)]
abstract class FoundationReference extends SubDecision
{
    /**
     * Reference to foundation of organ.
     */
    #[ManyToOne(
        targetEntity: Foundation::class,
        inversedBy: 'references',
        cascade: ['persist'],
    )]
    #[JoinColumn(
        name: 'r_meeting_type',
        referencedColumnName: 'meeting_type',
    )]
    #[JoinColumn(
        name: 'r_meeting_number',
        referencedColumnName: 'meeting_number',
    )]
    #[JoinColumn(
        name: 'r_decision_point',
        referencedColumnName: 'decision_point',
    )]
    #[JoinColumn(
        name: 'r_decision_number',
        referencedColumnName: 'decision_number',
    )]
    #[JoinColumn(
        name: 'r_sequence',
        referencedColumnName: 'sequence',
    )]
    public Foundation $foundation;

    #[Override]
    public function getTranslatedContent(
        TranslatorInterface $translator,
        AppLanguages $language,
    ): string {
        $replacements = [
            '%ORGAN_TYPE%' => $this->foundation->organType->trans(
                $translator,
                $language->getLangParam(),
            ),
            '%ORGAN_ABBR%' => $this->foundation->abbr,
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
