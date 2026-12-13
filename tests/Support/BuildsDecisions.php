<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Entity\Register\Decision;
use App\Entity\Register\Enums\MeetingTypes;
use App\Entity\Register\Meeting;
use App\Entity\Register\SubDecision\Other;
use DateTimeImmutable;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Builds the chain of meeting, decision and subdecision the register is made of.
 *
 * The order in which the parts are put together is not arbitrary: each level copies the identity of the one above
 * it is attached, so a decision has to know its meeting before a subdecision joins it, and its point and number
 * before that. Every builder here attaches in that order.
 */
trait BuildsDecisions
{
    /**
     * @param int<0, max> $number
     */
    protected function meeting(
        MeetingTypes $type = MeetingTypes::VV,
        int $number = 3,
        string $date = '2026-08-20',
    ): Meeting {
        $meeting = new Meeting();
        $meeting->type = $type;
        $meeting->setNumber($number);
        $meeting->date = new DateTimeImmutable($date);

        return $meeting;
    }

    protected function decision(
        ?Meeting $meeting = null,
        int $point = 5,
        int $number = 1,
    ): Decision {
        $decision = new Decision();
        // setMeeting also initializes the subdecision collection, so it must run before any subdecision is added.
        $decision->setMeeting($meeting ?? $this->meeting());
        $decision->point = $point;
        $decision->number = $number;

        return $decision;
    }

    /**
     * A subdecision containing literal text, which is the one shape that does not go through a template.
     */
    protected function other(
        Decision $decision,
        string $content,
        int $sequence = 1,
        ?string $contentEN = null,
    ): Other {
        $other = new Other();
        $other->contentNL = $content;
        $other->contentEN = $contentEN;
        $other->sequence = $sequence;
        $other->setDecision($decision);

        return $other;
    }

    /**
     * A translator that returns the source string, so a test reads the template the entity requested.
     */
    protected function translator(string $locale = 'nl'): TranslatorInterface
    {
        $translator = self::createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturnArgument(0);
        $translator->method('getLocale')->willReturn($locale);

        return $translator;
    }
}
