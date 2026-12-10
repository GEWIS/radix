<?php

declare(strict_types=1);

namespace App\Tests\Integration\LiveComponent\User\Admin;

use App\Entity\Association\Member;
use App\Entity\User\Group;
use App\Entity\User\GroupMembership;
use App\Repository\Association\BodyRepository;
use App\Repository\User\GroupRepository;
use App\Tests\Integration\DatabaseTestCase;
use App\Tests\Support\BuildsScimAdministration;
use App\Twig\Components\User\Admin\ScimGroupContentsOverview;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

use function array_intersect;
use function array_map;
use function sprintf;

final class ScimGroupContentsOverviewTest extends DatabaseTestCase
{
    use BuildsScimAdministration;

    protected function setUp(): void
    {
        parent::setUp();

        $this->authenticate(8000);
        $this->pushRequestWithSession();
        $this->grantSudo();
    }

    public function testTheDefaultPageSizeMatchesTheAdminTables(): void
    {
        $component = $this->component($this->aCustomGroup());

        self::assertSame(
            10,
            $component->pageSize,
        );
    }

    public function testGoingToAPageServesThatPagesMembers(): void
    {
        $group = $this->aCustomGroup();
        $members = $this->entityManager
            ->getRepository(Member::class)
            ->findBy(
                [],
                [
                    'lidnr' => 'ASC',
                ],
                12,
            );
        self::assertCount(
            12,
            $members,
        );
        foreach ($members as $member) {
            $group->addMember($member);
        }

        $this->entityManager->flush();

        $component = $this->component($group);
        $first = array_map(
            $this->memberLidnr(...),
            $component->getRows(),
        );
        self::assertCount(
            10,
            $first,
        );
        self::assertSame(
            12,
            $component->getTotalCount(),
        );

        $component->gotoPage(2);

        $second = array_map(
            $this->memberLidnr(...),
            $component->getRows(),
        );
        self::assertSame(
            2,
            $component->page,
        );
        self::assertSame(
            [
                $members[10]->lidnr,
                $members[11]->lidnr,
            ],
            $second,
        );
        self::assertEmpty(array_intersect($first, $second));
    }

    public function testGoingToAPageServesThatPagesNestedGroups(): void
    {
        $group = $this->aCustomGroup();
        $children = [];
        for ($i = 1; $i <= 12; $i++) {
            $child = $this->aCustomGroup(
                null,
                sprintf(
                    'Contained %02d',
                    $i,
                ),
            );
            $children[] = $child;
            $group->addNestedGroup($child);
        }

        $this->entityManager->flush();

        $component = $this->component($group);
        self::assertCount(
            10,
            $component->getContainedRows(),
        );

        $component->gotoPage(
            2,
            ScimGroupContentsOverview::NESTED,
        );

        self::assertSame(
            2,
            $component->getPageOf(ScimGroupContentsOverview::NESTED),
        );
        self::assertSame(
            [
                $children[10]->id,
                $children[11]->id,
            ],
            array_map(
                static fn ($membership): ?int => $membership->childGroup?->id,
                $component->getContainedRows(),
            ),
        );
    }

    public function testAPageBeyondTheLastOneStopsAtTheLastOne(): void
    {
        $component = $this->component($this->aCustomGroup());

        $component->gotoPage(999);

        self::assertSame(
            $component->getTotalPages(),
            $component->page,
        );
    }

    public function testAnUnsupportedPageSizeFallsBackToTheSmallestOfferedSize(): void
    {
        $component = $this->component($this->aCustomGroup());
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
    }

    public function testABodyGroupHasNoNestedGroupsTableRows(): void
    {
        $group = $this->aCustomGroup(
            self::getContainer()->get(BodyRepository::class)->findAll()[0],
        );

        $component = $this->component($group);

        self::assertSame(
            0,
            $component->getTotalCount(ScimGroupContentsOverview::NESTED),
        );
    }

    public function testTheMemberFormPostsToTheAddMemberAction(): void
    {
        $group = $this->aCustomGroup();
        $form = $this->component($group)->getMemberForm();

        self::assertSame(
            'member_lookup',
            $form->vars['name'],
        );
        self::assertStringContainsString(
            '/admin/groups/' . $group->id . '/members',
            (string) $form->vars['action'],
        );
    }

    public function testTheComponentReChecksTheGroupPermission(): void
    {
        $group = $this->aCustomGroup();
        $component = $this->component($group);
        self::getContainer()->get('security.token_storage')->setToken(null);

        $this->expectException(AccessDeniedException::class);

        $component->getRows();
    }

    private function memberLidnr(GroupMembership $membership): int
    {
        self::assertNotNull($membership->member);

        return $membership->member->lidnr;
    }

    private function component(Group $group): ScimGroupContentsOverview
    {
        $component = new ScimGroupContentsOverview(
            self::getContainer()->get(GroupRepository::class),
            self::getContainer()->get(FormFactoryInterface::class),
            self::getContainer()->get(UrlGeneratorInterface::class),
            self::getContainer()->get(Security::class),
        );
        $component->group = $group;

        return $component;
    }
}
