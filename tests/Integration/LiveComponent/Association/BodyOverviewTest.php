<?php

declare(strict_types=1);

namespace App\Tests\Integration\LiveComponent\Association;

use App\Entity\Association\Body;
use App\Entity\Register\Enums\BodyTypes;
use App\Repository\Association\BodyRepository;
use App\Tests\Integration\DatabaseTestCase;
use App\Twig\Components\Association\BodyOverview;
use Symfony\Component\HttpFoundation\Request;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\Metadata\UrlMapping;

use function array_map;
use function array_slice;
use function count;
use function str_contains;
use function strtolower;

/**
 * One overview of the bodies of a kind: the installed ones, the abrogated ones, or a search over either. The labels
 * belong to the committees alone, and the fraternities are drawn in an order that is fixed for the page view.
 */
final class BodyOverviewTest extends DatabaseTestCase
{
    public function testTheCommitteeOverviewOffersItsLabels(): void
    {
        $overview = $this->overview(BodyTypes::Committee);

        self::assertNotEmpty($overview->getLabels());
        self::assertNotEmpty($overview->getBodies());
        self::assertLessThanOrEqual(
            $overview->getTotalCount(),
            count($overview->getBodies()),
        );
        self::assertSame(
            $overview->getTotalCount() > count($overview->getBodies()),
            $overview->hasMore(),
        );
    }

    public function testAnOverviewOfAnotherKindOfBodyOffersNoLabels(): void
    {
        $overview = $this->overview(BodyTypes::Fraternity);
        // A reader can arrive with a label filter in the address, but the panel cannot show it, so it is not applied.
        $overview->labelFilters = [
            1,
            2,
        ];

        self::assertSame(
            [],
            $overview->getLabels(),
        );

        self::assertLessThanOrEqual(
            $overview->getTotalCount(),
            count($overview->getBodies()),
        );
    }

    public function testTheAbrogatedListIsTheOtherHalf(): void
    {
        $installed = $this->overview(BodyTypes::Committee);
        $abrogated = $this->overview(BodyTypes::Committee);
        $abrogated->abrogated = true;

        $installedIds = array_map(
            static fn (Body $body): ?int => $body->id,
            $installed->getBodies(),
        );
        $abrogatedIds = array_map(
            static fn (Body $body): ?int => $body->id,
            $abrogated->getBodies(),
        );

        foreach ($abrogatedIds as $id) {
            self::assertNotContains(
                $id,
                $installedIds,
            );
        }

        foreach ($abrogated->getBodies() as $body) {
            self::assertNotNull($body->abrogationDate);
        }

        foreach ($installed->getBodies() as $body) {
            self::assertNull($body->abrogationDate);
        }
    }

    public function testASearchNarrowsByNameOrAbbreviation(): void
    {
        $all = $this->overview(BodyTypes::Committee);
        $any = $all->getBodies()[0] ?? null;
        self::assertInstanceOf(
            Body::class,
            $any,
        );

        $searching = $this->overview(BodyTypes::Committee);
        $searching->search = $any->abbr;

        $found = $searching->getBodies();

        self::assertNotEmpty($found);
        $needle = strtolower($any->abbr);
        foreach ($found as $body) {
            self::assertTrue(
                $needle === strtolower($body->abbr)
                || str_contains(
                    strtolower($body->name),
                    $needle,
                ),
            );
        }

        self::assertLessThanOrEqual(
            $all->getTotalCount(),
            $searching->getTotalCount(),
        );
    }

    public function testALabelFilterNarrowsToTheBodiesCarryingIt(): void
    {
        $overview = $this->overview(BodyTypes::Committee);
        $label = null;
        foreach ($overview->getBodies() as $body) {
            $carried = $body->bodyInformation?->getLiveRevision()?->getLabels()->first();
            if (
                false === $carried
                || null === $carried
            ) {
                continue;
            }

            $label = $carried;

            break;
        }

        self::assertNotNull(
            $label,
            'The seed gives a committee page a label.',
        );

        $expected = self::getContainer()->get(BodyRepository::class)->findOverviewIds(
            BodyTypes::Committee,
            false,
            '',
            [(int) $label->id],
        );
        self::assertNotEmpty($expected);

        $filtered = $this->overview(BodyTypes::Committee);
        $filtered->labelFilters = [(int) $label->id];

        self::assertSame(
            $expected,
            array_map(
                static fn (Body $body): ?int => $body->id,
                $filtered->getBodies(),
            ),
        );
        self::assertSame(
            count($expected),
            $filtered->getTotalCount(),
        );
    }

    public function testASharedLabelLinkPreSelectsWhatTheOverviewOffers(): void
    {
        $offered = array_map(
            static fn ($label): int => (int) $label->id,
            $this->overview(BodyTypes::Committee)->getLabels(),
        );
        self::assertNotEmpty($offered);

        $request = new Request(['labels' => (string) $offered[0] . ',999999']);
        $request->setSession(self::getContainer()->get('session.factory')->createSession());
        self::getContainer()->get('request_stack')->push($request);

        $overview = $this->overview(BodyTypes::Committee);
        $overview->mount();

        self::assertSame(
            [$offered[0]],
            $overview->labelFilters,
        );
    }

    public function testTheDrawnOrderIsKeptForAsLongAsTheVisitorStays(): void
    {
        $overview = $this->overview(BodyTypes::Fraternity);
        $overview->shuffle = true;
        $overview->seed = 424242;

        $first = array_map(
            static fn (Body $body): ?int => $body->id,
            $overview->getBodies(),
        );

        $same = $this->overview(BodyTypes::Fraternity);
        $same->shuffle = true;
        $same->seed = 424242;

        self::assertSame(
            $first,
            array_map(
                static fn (Body $body): ?int => $body->id,
                $same->getBodies(),
            ),
        );
    }

    public function testAskingForMoreGrowsTheWindowInsteadOfReshuffling(): void
    {
        $overview = $this->overview(BodyTypes::Committee);
        $overview->shuffle = true;
        $seed = $overview->seed;
        $first = array_map(
            static fn (Body $body): ?int => $body->id,
            $overview->getBodies(),
        );

        $overview->loadMore();

        self::assertSame(
            $seed,
            $overview->seed,
        );
        self::assertSame(
            $first,
            array_slice(
                array_map(
                    static fn (Body $body): ?int => $body->id,
                    $overview->getBodies(),
                ),
                0,
                count($first),
            ),
        );
    }

    /**
     * The two lists on one page are the same component, so the abrogated one writes to and reads from its own query
     * string parameter; otherwise the two would filter each other.
     */
    public function testTheAbrogatedListKeepsItsSearchToItself(): void
    {
        $installed = $this->overview(BodyTypes::Committee);
        $abrogated = $this->overview(BodyTypes::Committee);
        $abrogated->abrogated = true;

        self::assertFalse(
            $installed->scopeSearchToThisList(new LiveProp())->url(),
            'The installed list keeps the parameter it already had.',
        );

        $rewritten = $abrogated->scopeSearchToThisList(new LiveProp())->url();
        self::assertInstanceOf(
            UrlMapping::class,
            $rewritten,
        );
        self::assertSame(
            'abrogated-search',
            $rewritten->as,
        );
    }

    private function overview(BodyTypes $type): BodyOverview
    {
        $overview = self::getContainer()->get(BodyOverview::class);
        $overview->type = $type->value;

        return $overview;
    }
}
