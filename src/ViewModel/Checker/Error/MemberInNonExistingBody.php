<?php

declare(strict_types=1);

namespace App\ViewModel\Checker\Error;

use App\Entity\Register\Meeting as MeetingModel;
use App\Entity\Register\Member as MemberModel;
use App\Entity\Register\SubDecision\Foundation as FoundationModel;
use App\Entity\Register\SubDecision\Installation as InstallationModel;
use App\ViewModel\Checker\Error;
use Override;

use function sprintf;

/**
 * Error for when a member is installed in a body that either is not yet created, or already abrogated.
 *
 * @extends Error<InstallationModel>
 */
class MemberInNonExistingBody extends Error
{
    public function __construct(
        MeetingModel $meeting,
        InstallationModel $installation,
    ) {
        parent::__construct(
            $meeting,
            $installation,
        );
    }

    /**
     * Return the member that is in a non-existing body.
     */
    public function getMember(): MemberModel
    {
        return $this->getSubDecision()->getMember();
    }

    /**
     * Get the body that does not exist anymore.
     */
    public function getBody(): FoundationModel
    {
        return $this->getSubDecision()->foundation;
    }

    #[Override]
    public function asText(): string
    {
        return sprintf(
            'Member %s (%d) is installed as "%s" in %s, which does not exist.',
            $this->getMember()->getFullName(),
            $this->getMember()->lidnr,
            $this->getSubDecision()->function->getName()->getMessage(),
            $this->getBody()->name,
        );
    }
}
