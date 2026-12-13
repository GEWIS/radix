<?php

declare(strict_types=1);

namespace App\ViewModel\Association;

use App\Entity\Association\MeetingDocument;
use App\Entity\Association\MeetingDocumentComment;

/**
 * One earlier meeting's part of a document discussion, shown read-only below the current meeting's thread.
 */
final readonly class MeetingDocumentPreviousDiscussion
{
    /**
     * @param list<MeetingDocumentComment> $comments
     */
    public function __construct(
        public MeetingDocument $document,
        public array $comments,
    ) {
    }

    public function commentCount(): int
    {
        $count = 0;

        foreach ($this->comments as $comment) {
            $count += $this->countThread($comment);
        }

        return $count;
    }

    private function countThread(MeetingDocumentComment $comment): int
    {
        $count = 1;

        foreach ($comment->getReplies() as $reply) {
            $count += $this->countThread($reply);
        }

        return $count;
    }
}
