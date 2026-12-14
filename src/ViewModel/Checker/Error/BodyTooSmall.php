<?php

declare(strict_types=1);

namespace App\ViewModel\Checker\Error;

use App\Entity\Register\Meeting as MeetingModel;
use App\Entity\Register\SubDecision\Foundation as FoundationModel;
use App\ViewModel\Checker\Error;
use Override;

use function sprintf;

/**
 * Error for when a body has fewer members than its type is allowed to have.
 *
 * A fraternity needs "tenminste 3 actieve dispuutsleden" (Internal Regulations art. 13.8) and a GMM taskforce
 * "tenminste 3 leden" (art. 16.5); every other body needs at least one member.
 *
 * @extends Error<FoundationModel>
 */
class BodyTooSmall extends Error
{
    public function __construct(
        MeetingModel $meeting,
        FoundationModel $foundation,
        private readonly int $members,
    ) {
        parent::__construct(
            $meeting,
            $foundation,
        );
    }

    /**
     * Get the body that is too small.
     */
    public function getBody(): FoundationModel
    {
        return $this->getSubDecision();
    }

    /**
     * Get the number of members the body does have.
     */
    public function getMembers(): int
    {
        return $this->members;
    }

    #[Override]
    public function asText(): string
    {
        return sprintf(
            '%s has %d active member(s), while a %s needs at least %d.',
            $this->getBody()->abbr,
            $this->getMembers(),
            $this->getBody()->bodyType->getName()->getMessage(),
            $this->getBody()->bodyType->getMinimumMembers(),
        );
    }
}
