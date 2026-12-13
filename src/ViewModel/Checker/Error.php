<?php

declare(strict_types=1);

namespace App\ViewModel\Checker;

use App\Entity\Register\Meeting as MeetingModel;
use App\Entity\Register\SubDecision as SubDecisionModel;

/**
 * Denotes an error that occurred while checking a database
 * i.e. the database is left in a wrong state
 *
 * @template T of SubDecisionModel
 */
abstract class Error
{
    /**
     * Create a new description.
     *
     * @param MeetingModel $meeting     Meeting for which the error is detected.
     * @param T            $subDecision The subdecision; it need not have been made during `$meeting`.
     */
    public function __construct(
        protected readonly MeetingModel $meeting,
        protected readonly SubDecisionModel $subDecision,
    ) {
    }

    public function getMeeting(): MeetingModel
    {
        return $this->meeting;
    }

    /**
     * @return T
     */
    public function getSubDecision(): SubDecisionModel
    {
        return $this->subDecision;
    }

    /**
     * Return a textual representation of the error.
     */
    abstract public function asText(): string;
}
