<?php

declare(strict_types=1);

namespace App\Tests\Entity\Association\SubDecision;

use App\Entity\Association\Body;
use App\Entity\Association\Decision;
use App\Entity\Association\Meeting;
use App\Entity\Association\SubDecision\Foundation;
use App\Entity\Register\Enums\BodyTypes;
use App\Entity\Register\Enums\MeetingTypes;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(Foundation::class)]
final class FoundationTest extends TestCase
{
    /**
     * Two foundations may share a name; the five coordinates of the founding decision distinguish their pages, so the
     * hash is built from those.
     */
    public function testTheFoundationHashIsBuiltFromItsOwnCoordinates(): void
    {
        $foundation = $this->foundation();

        self::assertSame(
            'BV-18.5.1.4',
            $foundation->getHash(),
        );
        self::assertSame(
            [
                'meeting_type' => MeetingTypes::BV,
                'meeting_number' => 18,
                'decision_point' => 5,
                'decision_number' => 1,
                'subdecision_sequence' => 4,
                'abbr' => 'TC',
                'name' => 'Taartcommissie',
                'bodytype' => BodyTypes::Committee,
            ],
            $foundation->toArray(),
        );
    }

    /**
     * When the projection is rebuilt without this foundation, the derived body may not be left pointing at a body
     * that no longer exists.
     */
    public function testClearingTheBodyLeavesItUninitialised(): void
    {
        $foundation = $this->foundation();
        $body = new Body();
        $foundation->body = $body;
        self::assertSame(
            $body,
            $foundation->body,
        );

        $foundation->clearBody();

        self::assertFalse(isset($foundation->body));
    }

    public function testANewFoundationHasNoReferencesYet(): void
    {
        self::assertCount(
            0,
            $this->foundation()->getReferences(),
        );
    }

    private function foundation(): Foundation
    {
        $meeting = new Meeting();
        $meeting->type = MeetingTypes::BV;
        $meeting->number = 18;
        $meeting->date = new DateTimeImmutable('2026-08-20');

        $decision = new Decision();
        $decision->setMeeting($meeting);
        $decision->point = 5;
        $decision->number = 1;

        $foundation = new Foundation();
        $foundation->abbr = 'TC';
        $foundation->name = 'Taartcommissie';
        $foundation->bodyType = BodyTypes::Committee;
        $foundation->sequence = 4;
        $foundation->setDecision($decision);

        return $foundation;
    }
}
