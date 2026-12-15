<?php

declare(strict_types=1);

namespace App\Tests\Twig\Components\Association;

use App\Entity\Register\Enums\MeetingTypes;
use App\Repository\Association\MeetingRepository;
use App\Twig\Components\Association\MeetingOverview;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Symfony\UX\LiveComponent\Attribute\LiveProp;

use function count;

/**
 * The meetings overview pages over a row shape of the repository's own rather than a `Paginator`, so it cannot
 * inherit the shared paging and has its own.
 */
#[CoversClass(MeetingOverview::class)]
final class MeetingOverviewTest extends TestCase
{
    /** @var list<int> */
    private array $pagesAskedFor = [];

    /**
     * Computing the last page runs the query while the page being left behind is still the current one, so the
     * rows must be queried for the page being asked for.
     */
    public function testGoingToAPageQueriesThatPage(): void
    {
        $overview = $this->overview(50);

        $overview->gotoPage(3);
        $overview->getRows();

        self::assertSame(
            3,
            $this->lastPageAskedFor(),
        );
    }

    public function testTheRowsOfTheNewPageAreNotTheOnesAlreadyRead(): void
    {
        $overview = $this->overview(50);

        $overview->getRows();
        $overview->gotoPage(2);
        $overview->getRows();

        self::assertSame(
            2,
            $this->lastPageAskedFor(),
        );
    }

    public function testAPagePastTheEndLandsOnTheLastOne(): void
    {
        $overview = $this->overview(15);
        $overview->page = 99;

        $overview->getRows();

        self::assertSame(
            2,
            $overview->page,
        );
        self::assertSame(
            2,
            $this->lastPageAskedFor(),
        );
    }

    public function testAPageIsQueriedOnlyOnceWhileNothingChanges(): void
    {
        $overview = $this->overview(50);

        $overview->getRows();
        $overview->getTotalCount();
        $overview->getTotalPages();

        self::assertCount(
            1,
            $this->pagesAskedFor,
        );
    }

    /**
     * The page prop is written to the URL, so a page can be linked to directly and survives a reload.
     */
    public function testThePageIsWrittenToTheUrl(): void
    {
        $attributes = new ReflectionProperty(
            MeetingOverview::class,
            'page',
        )->getAttributes(LiveProp::class);

        self::assertCount(
            1,
            $attributes,
        );
        // Read as written rather than through the instance: `LiveProp` keeps the flag private.
        self::assertTrue($attributes[0]->getArguments()['url'] ?? false);
    }

    private function lastPageAskedFor(): int
    {
        self::assertNotEmpty($this->pagesAskedFor);

        return $this->pagesAskedFor[count($this->pagesAskedFor) - 1];
    }

    private function overview(int $total): MeetingOverview
    {
        $repository = self::createStub(MeetingRepository::class);
        $repository->method('paginateForOverview')->willReturnCallback(
            function (
                ?MeetingTypes $type,
                ?int $number,
                int $page,
                int $pageSize,
                bool $excludeVirtual = false,
            ) use ($total): array {
                $this->pagesAskedFor[] = $page;

                return [
                    'items' => [],
                    'total' => $total,
                ];
            },
        );

        $overview = new MeetingOverview($repository);
        $overview->pageSize = MeetingOverview::PAGE_SIZES[0];

        return $overview;
    }
}
