<?php

declare(strict_types=1);

namespace App\Tests\Integration\LiveComponent\User\Admin;

use App\Entity\User\Enums\UserRoles;
use App\Security\User\SudoVoter;
use App\Tests\Integration\DatabaseTestCase;
use App\Tests\Support\BuildsScimAdministration;
use App\Twig\Components\User\Admin\GroupsOverview;
use ReflectionClass;
use Symfony\Component\Security\Http\Attribute\IsGranted;

use function range;
use function sort;
use function sprintf;

/**
 * The association-wide custom groups page: which groups a page contains once the search and the
 * sort have been applied, and the access rule the component enforces.
 */
final class GroupsOverviewTest extends DatabaseTestCase
{
    use BuildsScimAdministration;

    public function testAPageOfGroupsArrivesSliced(): void
    {
        foreach (
            range(
                1,
                12,
            ) as $i
        ) {
            $this->aCustomGroup(
                null,
                sprintf(
                    'Group %02d',
                    $i,
                ),
            );
        }

        $overview = $this->overview();
        $rows = $overview->getGroups();

        self::assertCount(
            10,
            $rows,
        );
        self::assertSame(
            12,
            $overview->getTotalCount(),
        );
        self::assertSame(
            2,
            $overview->getTotalPages(),
        );

        // The default sort is by name, ascending.
        $names = [];
        foreach ($rows as $row) {
            $names[] = $row->displayName;
        }

        $sorted = $names;
        sort($sorted);
        self::assertSame(
            $sorted,
            $names,
        );
        self::assertSame(
            'Group 01',
            $names[0],
        );

        $overview->gotoPage(2);
        $second = [];
        foreach ($overview->getGroups() as $row) {
            $second[] = $row->displayName;
        }

        self::assertSame(
            [
                'Group 11',
                'Group 12',
            ],
            $second,
        );
    }

    public function testTheSearchNarrowsToMatchingNames(): void
    {
        $this->aCustomGroup(
            null,
            'Alpha group',
        );
        $this->aCustomGroup(
            null,
            'Beta group',
        );

        $overview = $this->overview();
        $overview->search = 'alpha';

        $rows = $overview->getGroups();

        self::assertCount(
            1,
            $rows,
        );
        self::assertSame(
            'Alpha group',
            $rows[0]->displayName,
        );
    }

    public function testToggleSortFlipsTheDirectionOfTheSameColumn(): void
    {
        $this->aCustomGroup(
            null,
            'Alpha group',
        );
        $this->aCustomGroup(
            null,
            'Beta group',
        );

        $overview = $this->overview();
        self::assertSame(
            'asc',
            $overview->direction,
        );

        $overview->toggleSort('name');
        self::assertSame(
            'desc',
            $overview->direction,
        );

        $names = [];
        foreach ($overview->getGroups() as $row) {
            $names[] = $row->displayName;
        }

        self::assertSame(
            [
                'Beta group',
                'Alpha group',
            ],
            $names,
        );
    }

    public function testANewColumnStartsAscendingOnTheFirstPage(): void
    {
        $overview = $this->overview();
        $overview->gotoPage(2);

        $overview->toggleSort('synced');

        self::assertSame(
            'synced',
            $overview->sort,
        );
        self::assertSame(
            'asc',
            $overview->direction,
        );
        self::assertSame(
            1,
            $overview->page,
        );
    }

    public function testAColumnThatIsNotOfferedIsIgnored(): void
    {
        $overview = $this->overview();

        $overview->toggleSort('password');

        self::assertSame(
            'name',
            $overview->sort,
        );
        self::assertSame(
            'asc',
            $overview->direction,
        );
    }

    public function testAStaleSortFallsBackToName(): void
    {
        foreach (
            range(
                1,
                3,
            ) as $i
        ) {
            $this->aCustomGroup(
                null,
                sprintf(
                    'Group %02d',
                    $i,
                ),
            );
        }

        $overview = $this->overview();
        $overview->sort = 'nonsense';

        $names = [];
        foreach ($overview->getGroups() as $row) {
            $names[] = $row->displayName;
        }

        $sorted = $names;
        sort($sorted);

        self::assertSame(
            $sorted,
            $names,
        );
    }

    /**
     * The component's access rule: the group admins of an allowed body, under a sudo grant. The
     * attributes are what the live-component framework enforces on the request; the component
     * itself is reached without one.
     */
    public function testTheComponentIsGatedToGroupAdminsUnderSudo(): void
    {
        $roles = [];
        foreach (new ReflectionClass(GroupsOverview::class)->getAttributes(IsGranted::class) as $attribute) {
            $roles[] = $attribute->newInstance()->attribute;
        }

        self::assertContains(
            UserRoles::GroupAdmin->value,
            $roles,
        );
        self::assertContains(
            SudoVoter::ATTRIBUTE,
            $roles,
        );
    }

    private function overview(): GroupsOverview
    {
        $this->authenticate(8000);

        $overview = self::getContainer()->get(GroupsOverview::class);
        self::assertInstanceOf(
            GroupsOverview::class,
            $overview,
        );

        return $overview;
    }
}
