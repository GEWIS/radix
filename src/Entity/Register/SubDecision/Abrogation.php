<?php

declare(strict_types=1);

namespace App\Entity\Register\SubDecision;

use App\Entity\Application\Enums\Languages;
use App\Repository\Register\SubDecision\AbrogationRepository;
use Doctrine\ORM\Mapping\Entity;
use Override;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Abrogation of a body.
 */
#[Entity(repositoryClass: AbrogationRepository::class)]
class Abrogation extends FoundationReference
{
    #[Override]
    protected function getTranslatedTemplate(
        TranslatorInterface $translator,
        Languages $language,
    ): string {
        return $translator->trans(
            '%BODY_TYPE% %BODY_ABBR% wordt opgeheven.',
            locale: $language->getLangParam(),
        );
    }
}
