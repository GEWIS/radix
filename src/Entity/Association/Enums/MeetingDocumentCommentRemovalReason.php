<?php

declare(strict_types=1);

namespace App\Entity\Association\Enums;

use Symfony\Component\Translation\TranslatableMessage;

/**
 * The board's reason for removing a comment. A reason is always recorded; "other" also requires an explanation.
 */
enum MeetingDocumentCommentRemovalReason: string
{
    case Offensive = 'offensive';
    case Irrelevant = 'irrelevant';
    case Unnecessary = 'unnecessary';
    case Duplicate = 'duplicate';
    case Other = 'other';

    public function label(): TranslatableMessage
    {
        return match ($this) {
            self::Offensive => new TranslatableMessage('Offensive or hurtful'),
            self::Irrelevant => new TranslatableMessage('Not about this document'),
            self::Unnecessary => new TranslatableMessage('Does not add to the discussion'),
            self::Duplicate => new TranslatableMessage('Duplicate'),
            self::Other => new TranslatableMessage('Other reason'),
        };
    }
}
