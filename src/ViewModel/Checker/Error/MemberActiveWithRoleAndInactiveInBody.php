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
 * Error for when a member is "Inactief Lid" and "Lid" in a body WITH special roles. We assume that the member should
 * be "Lid" and NOT "Inactief Lid".
 *
 * @extends Error<InstallationModel>
 */
class MemberActiveWithRoleAndInactiveInBody extends Error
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
     * Get the member who is installed as "Inactief Lid" and "Lid" with special roles.
     */
    public function getMember(): MemberModel
    {
        return $this->getSubDecision()->getMember();
    }

    /**
     * Get the body the member is installed in.
     */
    public function getBody(): FoundationModel
    {
        return $this->getSubDecision()->foundation;
    }

    #[Override]
    public function asText(): string
    {
        return sprintf(
            'Member %s (%d) is installed as "Lid" in %s with special roles but is also installed as "Inactief Lid".',
            $this->getMember()->getFullName(),
            $this->getMember()->lidnr,
            $this->getBody()->name,
        );
    }
}
