<?php

declare(strict_types=1);

namespace App\Tests\Integration\LiveComponent\User\Admin;

use App\Entity\Association\Body;
use App\Entity\User\GroupPermission;
use App\Repository\Association\BodyRepository;
use App\Repository\User\GroupPermissionRepository;
use App\Tests\Integration\DatabaseTestCase;
use App\Twig\Components\User\Admin\GroupPermissionsOverview;

use function array_intersect;
use function array_map;

final class GroupPermissionsOverviewTest extends DatabaseTestCase
{
    public function testTheDefaultPageSizeMatchesTheAdminTables(): void
    {
        self::assertSame(
            10,
            $this->overview()->pageSize,
        );
    }

    public function testGoingToAPageServesThatPagesBodies(): void
    {
        $overview = $this->overview();
        $first = array_map(
            static fn (Body $body): int => (int) $body->id,
            $overview->getRows(),
        );

        self::assertCount(
            10,
            $first,
        );
        self::assertGreaterThan(
            10,
            $overview->getTotalCount(),
        );

        $overview->gotoPage(2);

        $second = array_map(
            static fn (Body $body): int => (int) $body->id,
            $overview->getRows(),
        );
        self::assertSame(
            2,
            $overview->page,
        );
        self::assertEmpty(array_intersect($first, $second));
    }

    public function testAPageBeyondTheLastOneStopsAtTheLastOne(): void
    {
        $overview = $this->overview();

        $overview->gotoPage(999);

        self::assertSame(
            $overview->getTotalPages(),
            $overview->page,
        );
        self::assertNotEmpty($overview->getRows());
    }

    public function testAnUnsupportedPageSizeFallsBackToTheSmallestOfferedSize(): void
    {
        $overview = $this->overview();
        $overview->pageSize = 7;

        $overview->onPageSizeUpdated();

        self::assertSame(
            10,
            $overview->pageSize,
        );
        self::assertSame(
            1,
            $overview->page,
        );
    }

    public function testAllowedBodyIdsAreExposedForTheToggle(): void
    {
        $body = self::getContainer()->get(BodyRepository::class)->findAll()[0];
        $this->entityManager->persist(new GroupPermission($body));
        $this->entityManager->flush();

        self::assertContains(
            (int) $body->id,
            $this->overview()->getAllowedBodyIds(),
        );
    }

    private function overview(): GroupPermissionsOverview
    {
        return new GroupPermissionsOverview(
            self::getContainer()->get(BodyRepository::class),
            self::getContainer()->get(GroupPermissionRepository::class),
        );
    }
}
