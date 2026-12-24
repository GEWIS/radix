<?php

declare(strict_types=1);

namespace App\Tests\Integration\LiveComponent\Association;

use App\Service\Association\QueryService;
use App\Tests\Integration\DatabaseTestCase;
use App\Twig\Components\Association\QueryResult;

use function array_keys;

final class QueryResultTest extends DatabaseTestCase
{
    public function testTheDefaultPageSizeMatchesTheQueryPageDefault(): void
    {
        $component = $this->component();

        self::assertSame(
            25,
            $component->pageSize,
        );
    }

    public function testAGotoPageServesTheRequestedSlice(): void
    {
        $component = $this->component();
        $component->pageSize = 10;

        $first = $component->getRows();
        self::assertCount(
            10,
            $first,
        );
        self::assertGreaterThan(
            10,
            $component->getTotalCount(),
        );

        $component->gotoPage(2);

        self::assertSame(
            2,
            $component->page,
        );
        self::assertCount(
            10,
            $component->getRows(),
        );
        self::assertNotSame(
            $first,
            $component->getRows(),
        );
    }

    public function testAPageBeyondTheLastOneStopsAtTheLastOne(): void
    {
        $component = $this->component();
        $component->pageSize = 10;

        $component->gotoPage(999);

        self::assertSame(
            $component->getTotalPages(),
            $component->page,
        );
        self::assertNotEmpty($component->getRows());
    }

    public function testAnUnsupportedPageSizeFallsBackToTheSmallestOfferedSize(): void
    {
        $component = $this->component();
        $component->pageSize = 7;

        $component->onPageSizeUpdated();

        self::assertSame(
            10,
            $component->pageSize,
        );
        self::assertSame(
            1,
            $component->page,
        );
        self::assertCount(
            10,
            $component->getRows(),
        );
    }

    public function testTheRowsAreTheScalarRowsTheQueryServiceReturns(): void
    {
        $component = $this->component();

        $rows = $component->getRows();

        self::assertNotEmpty($rows);
        foreach ($rows as $row) {
            self::assertSame(
                ['lidnr'],
                array_keys($row),
            );
        }
    }

    private function component(): QueryResult
    {
        $component = new QueryResult(self::getContainer()->get(QueryService::class));
        $component->query = 'SELECT m.lidnr FROM db:Member m';

        return $component;
    }
}
