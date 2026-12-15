<?php

declare(strict_types=1);

namespace App\ViewModel\Association;

use App\Entity\Application\Enums\RevisionStatus;
use App\Entity\Association\Body;
use App\Entity\Association\BodyInformation;

/**
 * One line of the bodies overview: the body, whether its page has ever been written, what is happening to it now, and
 * whether anything of it is on the website.
 *
 * A body with no page at all is the ordinary starting state rather than an error, so everything about the page is
 * optional here and the screen shows "not started" instead of hiding the row.
 */
final readonly class BodyPageRow
{
    public function __construct(
        public Body $body,
        public ?BodyInformation $page,
        public ?RevisionStatus $status,
        public ?int $revisionNumber,
        public ?int $currentRevisionId,
        public bool $published,
        // The revision visitors are seeing while the working one is not, so a page with a draft or a rejected revision
        // in hand is not read as one with nothing on the website. Null when the working revision is the live one.
        public ?int $liveRevisionNumber,
        // The working draft follows a review that requested changes, so there is feedback waiting to be acted on.
        public bool $changesRequested,
    ) {
    }

    public static function fromBody(Body $body): self
    {
        $page = $body->bodyInformation;
        $current = $page?->getCurrentRevision();
        $previous = $current?->getPreviousRevision();

        return new self(
            body: $body,
            page: $page,
            status: $current?->getStatus(),
            revisionNumber: $current?->getRevisionNumber(),
            currentRevisionId: $current?->id,
            published: true === $page?->isPublished(),
            liveRevisionNumber: $current?->getLiveCounterpart()?->getRevisionNumber(),
            changesRequested: RevisionStatus::Draft === $current?->getStatus()
                && RevisionStatus::ChangesRequested === $previous?->getStatus(),
        );
    }

    /**
     * @param iterable<Body> $bodies
     *
     * @return list<self>
     */
    public static function fromBodies(iterable $bodies): array
    {
        $rows = [];

        foreach ($bodies as $body) {
            $rows[] = self::fromBody($body);
        }

        return $rows;
    }
}
