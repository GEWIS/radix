<?php

declare(strict_types=1);

namespace App\Tests\Entity\Register\SubDecision;

use App\Entity\Application\Enums\Languages;
use App\Entity\Register\Enums\BodyTypes;
use App\Entity\Register\Member;
use App\Entity\Register\SubDecision\BodyRegulation;
use App\Tests\Support\BuildsDecisions;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ValueError;

#[CoversClass(BodyRegulation::class)]
final class BodyRegulationTest extends TestCase
{
    use BuildsDecisions;

    /**
     * The document is a regulation of a committee, a fraternity or the financial audit committee; those are the kinds
     * the association can adopt one for.
     */
    public function testTheDocumentKindFollowsTheBodyKind(): void
    {
        self::assertSame(
            'Het commissiereglement van TC door Test Lid, versie 2.0 van 1 maart 2026 wordt goedgekeurd.',
            $this->regulation(BodyTypes::Committee)->getTranslatedContent(
                $this->translator(),
                Languages::Dutch,
            ),
        );
        self::assertSame(
            'Het commissiereglement van KCC door Test Lid, versie 2.0 van 1 maart 2026 wordt goedgekeurd.',
            $this->regulation(BodyTypes::KCC)->getTranslatedContent(
                $this->translator(),
                Languages::Dutch,
            ),
        );
        self::assertSame(
            'Het dispuutsreglement van DZ door Test Lid, versie 2.0 van 1 maart 2026 wordt goedgekeurd.',
            $this->regulation(BodyTypes::Fraternity)->getTranslatedContent(
                $this->translator(),
                Languages::Dutch,
            ),
        );
    }

    /**
     * A body that cannot have a regulation has no wording for one; refusing loudly is better than recording a
     * regulation under a name that does not exist.
     */
    public function testAnBodyKindWithoutRegulationsIsRefused(): void
    {
        $this->expectException(ValueError::class);

        $this->regulation(BodyTypes::SC)->getTranslatedContent(
            $this->translator(),
            Languages::Dutch,
        );
    }

    public function testADisapprovedRegulationDoesNotMentionChanges(): void
    {
        $regulation = $this->regulation(BodyTypes::Committee);
        $regulation->approval = false;
        $regulation->changes = true;

        self::assertSame(
            'Het commissiereglement van TC door Test Lid, versie 2.0 van 1 maart 2026 wordt afgekeurd.',
            $regulation->getTranslatedContent(
                $this->translator(),
                Languages::Dutch,
            ),
        );
    }

    public function testAnApprovedChangedRegulationSaysSo(): void
    {
        $regulation = $this->regulation(BodyTypes::Committee);
        $regulation->changes = true;

        self::assertSame(
            'Het commissiereglement van TC door Test Lid, versie 2.0 van 1 maart 2026 wordt goedgekeurd met '
            . 'genoemde wijzigingen.',
            $regulation->getTranslatedContent(
                $this->translator(),
                Languages::Dutch,
            ),
        );
    }

    /**
     * The date follows the language the decision is read in, not the language it was entered in.
     */
    public function testTheDateFollowsTheLanguage(): void
    {
        self::assertSame(
            'Het commissiereglement van TC door Test Lid, versie 2.0 van 1 March 2026 wordt goedgekeurd.',
            $this->regulation(BodyTypes::Committee)->getTranslatedContent(
                $this->translator(),
                Languages::English,
            ),
        );
    }

    private function regulation(BodyTypes $type): BodyRegulation
    {
        $regulation = new BodyRegulation();
        $regulation->abbr = match ($type) {
            BodyTypes::Fraternity => 'DZ',
            BodyTypes::KCC => 'KCC',
            default => 'TC',
        };
        $regulation->bodyType = $type;
        $regulation->version = '2.0';
        $regulation->date = new DateTimeImmutable('2026-03-01');
        $regulation->approval = true;
        $regulation->changes = false;
        $regulation->sequence = 1;
        $regulation->setMember($this->member());
        $regulation->setDecision($this->decision());

        return $regulation;
    }

    private function member(): Member
    {
        $member = new Member();
        $member->lidnr = 8100;
        $member->initials = 'T.';
        $member->firstName = 'Test';
        $member->middleName = '';
        $member->lastName = 'Lid';
        $member->changedOn = new DateTimeImmutable('2026-01-01');

        return $member;
    }
}
