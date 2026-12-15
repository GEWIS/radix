<?php

declare(strict_types=1);

namespace App\ViewModel\Checker\Error;

use App\Entity\Register\Enums\BodyTypes;
use App\Entity\Register\Enums\MeetingTypes;
use App\Entity\Register\SubDecision\Foundation as FoundationModel;
use App\ViewModel\Checker\Error;
use Override;

use function sprintf;

/**
 * Error for when a body is founded during a meeting that it cannot be founded in.
 *
 * ALV-commissies can only be created during ALV's
 * All other bodies can only be created during BV's and Virt's
 *
 * @extends Error<FoundationModel>
 */
class BodyMeetingType extends Error
{
    public function __construct(FoundationModel $foundation)
    {
        parent::__construct(
            $foundation->decision->meeting,
            $foundation,
        );
    }

    /**
     * Get the body that was founded.
     */
    public function getBody(): FoundationModel
    {
        return $this->getSubDecision();
    }

    /**
     * Get the type of body that was founded.
     */
    public function getBodyType(): BodyTypes
    {
        return $this->getSubDecision()->bodyType;
    }

    /**
     * Get the type of meeting in which the body was founded.
     */
    public function getMeetingType(): MeetingTypes
    {
        return $this->getSubDecision()->decision->meeting->type;
    }

    #[Override]
    public function asText(): string
    {
        return sprintf(
            'Body %s of type %s cannot be founded during a meeting of type %s.',
            $this->getBody()->name,
            $this->getBodyType()->value,
            $this->getMeetingType()->value,
        );
    }
}
