<?php

declare(strict_types=1);

namespace App\Entity\Decision\Enums;

use Symfony\Component\Translation\TranslatableMessage;

/**
 * Whether a comment left the thread because its author withdrew it or because the board removed it.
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
