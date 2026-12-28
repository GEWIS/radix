<?php

declare(strict_types=1);

namespace App\Tests\Integration\LiveComponent\Application;

use App\Tests\Integration\DatabaseTestCase;
use App\Twig\Components\Application\ReleaseNotesOverview;
use App\ViewModel\Application\ReleaseNotes\Release;

use function array_map;
use function array_unique;
use function count;
use function end;

final class ReleaseNotesOverviewTest extends DatabaseTestCase
{
    public function testLoadingMoreReachesTheOldestRelease(): void
    {
        $overview = self::getContainer()->get(ReleaseNotesOverview::class);
        self::assertInstanceOf(
            ReleaseNotesOverview::class,
            $overview,
        );

        self::assertCount(
            ReleaseNotesOverview::STEP,
            $overview->getReleases(),
        );
        self::assertTrue($overview->hasMore());

        $overview->loadMore();
        self::assertCount(
            2 * ReleaseNotesOverview::STEP,
            $overview->getReleases(),
        );

        $requests = 1;
        while ($overview->hasMore()) {
            $overview->loadMore();
            ++$requests;

            self::assertLessThan(
                100,
                $requests,
                'Loading more must reach the end of the changelog.',
            );
        }

        $versions = array_map(
            static fn (Release $release): string => $release->version,
            $overview->getReleases(),
        );
        self::assertCount(
            count($versions),
            array_unique($versions),
        );
        self::assertSame(
            'v5.0.0',
            end($versions),
        );
    }
}
