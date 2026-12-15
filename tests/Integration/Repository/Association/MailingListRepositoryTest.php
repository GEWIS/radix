<?php

declare(strict_types=1);

namespace App\Tests\Integration\Repository\Association;

use App\Entity\Register\MailingList as RegisterMailingList;
use App\Entity\Register\MailingListMember as RegisterMailingListMember;
use App\Repository\Association\MailingListMemberRepository;
use App\Repository\Association\MailingListRepository;
use App\Tests\Integration\DatabaseTestCase;
use App\Tests\Support\RegisterBuilder;
use Doctrine\ORM\EntityManagerInterface;
use Override;

use function count;
use function iterator_to_array;
use function sort;

final class MailingListRepositoryTest extends DatabaseTestCase
{
    private MailingListRepository $lists;

    private MailingListMemberRepository $members;

    private EntityManagerInterface $register;

    private RegisterBuilder $build;

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $register = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(
            EntityManagerInterface::class,
            $register,
        );

        $this->register = $register;
        $this->lists = self::getContainer()->get(MailingListRepository::class);
        $this->members = self::getContainer()->get(MailingListMemberRepository::class);
        $this->build = new RegisterBuilder($register);
    }

    public function testPaginateListsOrdersByNameAndClampsThePage(): void
    {
        $page = iterator_to_array(
            $this->lists->paginateLists(
                1,
                1,
            ),
            false,
        );

        self::assertCount(
            1,
            $page,
        );

        $all = iterator_to_array(
            $this->lists->paginateLists(
                1,
                100,
            ),
            false,
        );
        self::assertGreaterThanOrEqual(
            2,
            count($all),
        );

        $names = [];
        foreach ($all as $list) {
            $names[] = $list->name;
        }

        $sorted = $names;
        sort($sorted);
        self::assertSame(
            $sorted,
            $names,
        );
    }

    public function testPaginateSubscribersIsScopedToTheListAndOrdered(): void
    {
        $page = iterator_to_array(
            $this->members->paginateSubscribers(
                'announcements',
                true,
                1,
                100,
            ),
            false,
        );

        self::assertNotEmpty($page);

        $previous = 0;
        foreach ($page as $membership) {
            self::assertSame(
                'announcements',
                $membership->mailingList->name,
            );
            self::assertGreaterThanOrEqual(
                $previous,
                $membership->member->lidnr,
            );
            $previous = $membership->member->lidnr;
        }

        self::assertSame(
            [],
            iterator_to_array($this->members->paginateSubscribers(
                'no-such-list',
                true,
                1,
                100,
            )),
        );
    }

    public function testADeletedSubscriberOnlyAppearsWhenDeletedOnesAreIncluded(): void
    {
        $registerList = $this->register->getRepository(RegisterMailingList::class)
            ->findOneBy(['name' => 'announcements']);
        self::assertInstanceOf(
            RegisterMailingList::class,
            $registerList,
        );

        $member = $this->build->member();
        $membership = new RegisterMailingListMember();
        $membership->mailingList = $registerList;
        $membership->setMember($member);
        $membership->email = (string) $member->email;
        $this->register->persist($membership);
        $this->register->flush();

        $member->deleted = true;
        $this->register->flush();

        $withoutDeleted = $this->memberNumbers(false);
        $withDeleted = $this->memberNumbers(true);

        self::assertNotContains(
            $member->lidnr,
            $withoutDeleted,
        );
        self::assertContains(
            $member->lidnr,
            $withDeleted,
        );
    }

    public function testPaginateSubscribersClampsThePage(): void
    {
        $page = iterator_to_array(
            $this->members->paginateSubscribers(
                'announcements',
                true,
                1,
                1,
            ),
            false,
        );

        self::assertCount(
            1,
            $page,
        );
    }

    /**
     * @return list<int>
     */
    private function memberNumbers(bool $includeDeleted): array
    {
        $numbers = [];
        foreach (
            $this->members->paginateSubscribers(
                'announcements',
                $includeDeleted,
                1,
                5000,
            ) as $membership
        ) {
            $numbers[] = $membership->member->lidnr;
        }

        return $numbers;
    }
}
