<?php

declare(strict_types=1);

namespace App\Entity\Association\Enums;

use Symfony\Component\Translation\TranslatableMessage;

/**
 * What the board expects members to do with a document at a meeting. A document can have several tags at once, except
 * that discussion and decision are mutually exclusive: a document marked for decision is no longer open for discussion.
 */
enum MeetingDocumentTag: string
{
    case Information = 'information';
    case Discussion = 'discussion';
    case Decision = 'decision';

    public function label(): TranslatableMessage
    {
        return match ($this) {
            self::Information => new TranslatableMessage('For information'),
            self::Discussion => new TranslatableMessage('Open for discussion'),
            self::Decision => new TranslatableMessage('For decision'),
        };
    }

    public function description(): TranslatableMessage
    {
        return match ($this) {
            self::Information => new TranslatableMessage('Read the document; no response is expected.'),
            self::Discussion => new TranslatableMessage('Ask questions and give feedback before the meeting.'),
            self::Decision => new TranslatableMessage('The meeting votes on this document.'),
        };
    }

    public function icon(): string
    {
        return match ($this) {
            self::Information => 'fa-circle-info',
            self::Discussion => 'fa-comments',
            self::Decision => 'fa-gavel',
        };
    }

    public function badgeClass(): string
    {
        return match ($this) {
            self::Information => 'badge-info',
            self::Discussion => 'badge-gewis-primary',
            self::Decision => 'badge-warning',
        };
    }
}
