<?php

declare(strict_types=1);

namespace App\Entity\Association\Enums;

use Override;
use Symfony\Contracts\Translation\TranslatableInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The two lightweight responses a member can leave on a meeting-document comment.
 */
enum MeetingDocumentCommentReactionType: string implements TranslatableInterface
{
    case Agree = 'agree';
    case Disagree = 'disagree';

    public function icon(): string
    {
        return match ($this) {
            self::Agree => 'fa-thumbs-up',
            self::Disagree => 'fa-thumbs-down',
        };
    }

    #[Override]
    public function trans(
        TranslatorInterface $translator,
        ?string $locale = null,
    ): string {
        return match ($this) {
            self::Agree => $translator->trans(
                'Agree',
                locale: $locale,
            ),
            self::Disagree => $translator->trans(
                'Disagree',
                locale: $locale,
            ),
        };
    }
}
