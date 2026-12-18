<?php

declare(strict_types=1);

namespace App\Tests\Integration\LiveComponent\User\Admin;

use App\Entity\User\Enums\UserRoles;
use App\Entity\User\Group;
use App\Security\User\SudoVoter;
use App\Service\Scim\ScimGroupResolver;
use App\Tests\Integration\DatabaseTestCase;
use App\Tests\Support\BuildsScimAdministration;
use App\Twig\Components\User\Admin\ScimSyncGroupsOverview;
use DateTimeImmutable;
use ReflectionClass;
use Symfony\Component\Security\Http\Attribute\IsGranted;

use function count;
use function mb_strtolower;
use function strcasecmp;

/**
 * The sync page's group list: every group the sync produces, whether or not the first push has
 * reached it, with the search, the sort and the direction toggle the page applies.
 */
final class ScimSyncGroupsOverviewTest extends DatabaseTestCase
{
    use BuildsScimAdministration;

    public function testAPageOfRowsArrivesSliced(): void
    {
        $overview = $this->overview();
        $total = count(
            self::getContainer()->get(ScimGroupResolver::class)->associationWideSourceKeys(),
        );

        $rows = $overview->getGroups();

        self::assertNotEmpty($rows);
        self::assertLessThanOrEqual(
            10,
            count($rows),
        );
        self::assertSame(
            $total,
            $overview->getTotalCount(),
        );

        $overview->gotoPage(2);
        self::assertCount(
            10,
            $overview->getGroups(),
        );
    }

    public function testTheSearchNarrowsToMatchingNames(): void
    {
        $overview = $this->overview();
        $overview->search = 'board';

        $rows = $overview->getGroups();

        self::assertNotEmpty(
            $rows,
            'The sync produces board groups.',
        );
        foreach ($rows as $row) {
            self::assertStringContainsString(
                'board',
                mb_strtolower(
                    $row->displayName,
                ),
            );
        }
    }

    public function testToggleSortFlipsTheDirectionOfTheSameColumn(): void
    {
        $overview = $this->overview();
        $ascending = [];
        foreach ($overview->getGroups() as $row) {
            $ascending[] = $row->displayName;
        }

        $overview->toggleSort('name');
        self::assertSame(
            'desc',
            $overview->direction,
        );

        $descending = [];
        foreach ($overview->getGroups() as $row) {
            $descending[] = $row->displayName;
        }

        // Each page reads its own slice, so the comparison is between the two ends of the
        // first page: the name that sorts first ascending sorts last descending.
        self::assertLessThan(
            0,
            strcasecmp(
                $ascending[0],
                $descending[0],
            ),
            'The same column, read from the other end.',
        );
    }

    /**
     * The synced sort puts a group the sync has never pushed after every pushed one, in either
     * direction: the page lists the groups the sync has not reached last, whichever way it sorts.
     */
    public function testTheSyncedSortKeepsNeverPushedGroupsLast(): void
    {
        $group = new Group(
            displayName: 'BOARD_Current',
        );
        $group->sourceKey = ScimGroupResolver::BOARD_CURRENT;
        $group->boardMarker = ScimGroupResolver::BOARD_CURRENT;
        $group->scimId = 'remote-board';
        $group->scimSyncedAt = new DateTimeImmutable('2025-01-02 00:00:00');
        $this->entityManager->persist($group);
        $this->entityManager->flush();

        $overview = $this->overview();

        $overview->sort = 'synced';
        $overview->direction = 'asc';
        $rows = $overview->getGroups();
        self::assertSame(
            'BOARD_Current',
            $rows[0]->displayName,
            'The pushed group comes first when the newest push sorts first.',
        );
        self::assertNull(
            $rows[count($rows) - 1]->scimSyncedAt,
            'A group never pushed sorts last.',
        );

        $overview->direction = 'desc';
        $rows = $overview->getGroups();
        self::assertNull(
            $rows[count($rows) - 1]->scimSyncedAt,
            'A group never pushed sorts last in either direction.',
        );
    }

    /**
     * The component's access rule: the administrators, under a sudo grant. The attributes are
     * what the live-component framework enforces on the request; the component itself is reached
     * without one.
     */
    public function testTheComponentIsGatedToAdministratorsUnderSudo(): void
    {
        $roles = [];
        foreach (new ReflectionClass(ScimSyncGroupsOverview::class)->getAttributes(IsGranted::class) as $attribute) {
            $roles[] = $attribute->newInstance()->attribute;
        }

        self::assertContains(
            UserRoles::Admin->value,
            $roles,
        );
        self::assertContains(
            SudoVoter::ATTRIBUTE,
            $roles,
        );
    }

    private function overview(): ScimSyncGroupsOverview
    {
        $this->authenticate(8000);

        $overview = self::getContainer()->get(ScimSyncGroupsOverview::class);
        self::assertInstanceOf(
            ScimSyncGroupsOverview::class,
            $overview,
        );

        return $overview;
    }
}
