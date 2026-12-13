<?php

declare(strict_types=1);

namespace App\Entity\Register\SubDecision\Member;

use App\Entity\Application\Enums\AppLanguages;
use App\Entity\Register\Member;
use App\Entity\Register\NamesMember;
use App\Entity\Register\SubDecision;
use App\Entity\Register\Traits\MemberAwareTrait;
use App\Repository\Register\SubDecision\Member\WarningRepository;
use Doctrine\ORM\Mapping\Entity;
use Override;
use Symfony\Contracts\Translation\TranslatorInterface;

use function assert;

/**
 * An official warning issued to a member by the board.
 */
#[Entity(repositoryClass: WarningRepository::class)]
class Warning extends SubDecision implements NamesMember
{
    use MemberAwareTrait;

    /**
     * Get the member who is warned.
     */
    public function getMember(): Member
    {
        // The trait keeps the association nullable for mapping reasons; a warning always names the member it is
        // issued to.
        assert(null !== $this->member);

        return $this->member;
    }

    #[Override]
    protected function getTranslatedTemplate(
        TranslatorInterface $translator,
        AppLanguages $language,
    ): string {
        return $translator->trans(
            'Het bestuur deelt een officiële waarschuwing uit aan %MEMBER%.',
            locale: $language->getLangParam(),
        );
    }

    #[Override]
    public function getTranslatedContent(
        TranslatorInterface $translator,
        AppLanguages $language,
    ): string {
        $replacements = ['%MEMBER%' => $this->getMember()->getFullName()];

        return $this->replaceContentPlaceholders(
            $this->getTranslatedTemplate(
                $translator,
                $language,
            ),
            $replacements,
        );
    }
}
