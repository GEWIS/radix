<?php

declare(strict_types=1);

namespace App\Service\Association;

use App\Entity\Application\Enums\NotificationType;
use App\Entity\Application\RevisionInterface;
use App\Entity\Association\BodyInformationRevision;
use App\Entity\User\Enums\UserRoles;
use App\Service\Application\AssociationMailboxes;
use App\Service\Application\RevisionNotificationInterface;
use Override;

use function assert;
use function sprintf;

/**
 * What a body writes about itself is reviewed by the board only.
 */
final readonly class BodyRevisionNotification implements RevisionNotificationInterface
{
    public function __construct(private AssociationMailboxes $mailboxes)
    {
    }

    #[Override]
    public function supports(RevisionInterface $revision): bool
    {
        return $revision instanceof BodyInformationRevision;
    }

    #[Override]
    public function awaitingReviewType(RevisionInterface $revision): NotificationType
    {
        return NotificationType::BodyInformationRevisionAwaitingReview;
    }

    #[Override]
    public function audienceRole(RevisionInterface $revision): UserRoles
    {
        return UserRoles::Board;
    }

    #[Override]
    public function reviewerMailboxes(RevisionInterface $revision): array
    {
        return [$this->mailboxes->internalAffairs()];
    }

    #[Override]
    public function reviewerMailSubject(RevisionInterface $revision): string
    {
        assert($revision instanceof BodyInformationRevision);

        return sprintf(
            'Body page submitted for review: %s',
            $revision->getBody()->abbr,
        );
    }
}
