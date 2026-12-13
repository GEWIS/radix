<?php

declare(strict_types=1);

namespace App\Entity\Association\Enums;

use Symfony\Component\Translation\TranslatableMessage;

/**
 * Whether a comment was withdrawn by its author or removed by the board.
 */
enum MeetingDocumentCommentRemovalKind: string
{
    case Withdrawn = 'withdrawn';
    case RemovedByBoard = 'removed_by_board';

    public function label(): TranslatableMessage
    {
        return match ($this) {
            self::Withdrawn => new TranslatableMessage('Withdrawn by the author'),
            self::RemovedByBoard => new TranslatableMessage('Removed by the board'),
        };
    }
}
