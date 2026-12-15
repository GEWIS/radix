<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service\Association;

use App\Entity\Association\Address as ProjectionAddress;
use App\Entity\Association\MailingList as ProjectionMailingList;
use App\Entity\Association\MailingListMember as ProjectionMailingListMember;
use App\Entity\Association\Member as ProjectionMember;
use App\Entity\Register\Address as RegisterAddress;
use App\Entity\Register\Enums\AddressTypes;
use App\Entity\Register\Enums\MembershipTypes;
use App\Entity\Register\Enums\PostalRegions;
use App\Entity\Register\Enums\Studies;
use App\Entity\Register\MailingList as RegisterMailingList;
use App\Entity\Register\MailingListMember as RegisterMailingListMember;
use App\Entity\Register\Member as RegisterMember;
use App\Repository\Register\MemberRepository;
use App\Service\Association\MemberService;
use App\Tests\Integration\DatabaseTestCase;
use App\Tests\Support\RegisterBuilder;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;

use function count;

/**
 * The projection of a member and everything attached to their record: their addresses and their mailing list
 * subscriptions. The register writes this as the member is written, and `app:decision:generate` rewrites all of it.
 */
#[CoversClass(MemberService::class)]
final class MemberServiceTest extends DatabaseTestCase
{
    private EntityManagerInterface $register;
    private EntityManagerInterface $projection;
    private RegisterBuilder $build;
    private MemberService $service;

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
        $this->projection = $this->entityManager;
        $this->build = new RegisterBuilder($register);
        $this->service = self::getContainer()->get(MemberService::class);
    }

    public function testGenerateExportsEveryRegisterMemberAndReportsProgress(): void
    {
        $total = count(self::getContainer()->get(MemberRepository::class)->findAll());
        self::assertGreaterThan(
            0,
            $total,
        );

        $progress = [];
        $this->service->generate(
            static function (int $current, int $total) use (&$progress): void {
                $progress[] = [
                    $current,
                    $total,
                ];
            },
        );

        self::assertNotEmpty($progress);
        self::assertSame(
            [
                1,
                $total,
            ],
            $progress[0],
        );
        self::assertSame(
            $total,
            $this->projection->getRepository(ProjectionMember::class)->count([]),
        );
    }

    public function testGenerateMemberCreatesTheProjectedMember(): void
    {
        $member = $this->build->member();

        $this->service->generateMember($member);
        $this->projection->flush();
        $this->projection->clear();

        $projected = $this->projectedMember($member->lidnr);

        self::assertNotNull($projected);
        self::assertSame(
            $member->firstName,
            $projected->firstName,
        );
        self::assertSame(
            $member->lastName,
            $projected->lastName,
        );
        self::assertSame(
            $member->email,
            $projected->email,
        );
        self::assertSame(
            '2000-01-01',
            $projected->birth->format('Y-m-d'),
        );
        self::assertSame(
            Studies::Unknown,
            $projected->study,
        );
        self::assertSame(
            MembershipTypes::Ordinary,
            $projected->type,
        );
    }

    public function testGenerateMemberUpdatesTheProjectedMemberRatherThanAddingOne(): void
    {
        $member = $this->build->member();

        $this->service->generateMember($member);
        $this->projection->flush();

        $member->lastName = 'Anders';
        $member->study = Studies::MCSE;
        $this->service->generateMember($member);
        $this->projection->flush();
        $this->projection->clear();

        $projected = $this->projectedMember($member->lidnr);

        self::assertNotNull($projected);
        self::assertSame(
            'Anders',
            $projected->lastName,
        );
        self::assertSame(
            Studies::MCSE,
            $projected->study,
        );
        self::assertSame(
            1,
            $this->projection->getRepository(ProjectionMember::class)->count(['lidnr' => $member->lidnr]),
        );
    }

    public function testGenerateMemberProjectsEveryAddressType(): void
    {
        $member = $this->build->member();

        foreach (AddressTypes::cases() as $type) {
            $this->address(
                $member,
                $type,
                'Straat ' . $type->value,
            );
        }

        $this->service->generateMember($member);
        $this->projection->flush();
        $this->projection->clear();

        foreach (AddressTypes::cases() as $type) {
            $address = $this->projectedAddress(
                $member->lidnr,
                $type,
            );

            self::assertNotNull($address);
            self::assertSame(
                'Straat ' . $type->value,
                $address->street,
            );
        }

        self::assertCount(
            3,
            $this->projectedMember($member->lidnr)?->getAddresses() ?? [],
        );
    }

    public function testGenerateAddressUpdatesTheAddressOfThatTypeInPlace(): void
    {
        $member = $this->build->member();
        $address = $this->address(
            $member,
            AddressTypes::Student,
            'Oude straat',
        );

        $address->street = 'Nieuwe straat';
        $this->service->generateAddress($address);
        $this->projection->flush();

        $projected = $this->projectedAddress(
            $member->lidnr,
            AddressTypes::Student,
        );

        self::assertNotNull($projected);
        self::assertSame(
            'Nieuwe straat',
            $projected->street,
        );
        self::assertSame(
            1,
            $this->projection->getRepository(ProjectionAddress::class)->count([
                'member' => $member->lidnr,
                'type' => AddressTypes::Student,
            ]),
        );
    }

    public function testGenerateAddressThrowsWhenTheMemberIsNotProjected(): void
    {
        $member = $this->build->member();
        $address = $this->address(
            $member,
            AddressTypes::Home,
            'Thuisstraat',
        );

        $this->service->deleteMember($member);
        $this->projection->flush();
        $this->projection->clear();

        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIsOrContains('Address without member');

        $this->service->generateAddress($address);
    }

    public function testDeleteAddressRemovesTheProjectedAddress(): void
    {
        $member = $this->build->member();
        $address = $this->address(
            $member,
            AddressTypes::Mail,
            'Poststraat',
        );
        self::assertNotNull(
            $this->projectedAddress(
                $member->lidnr,
                AddressTypes::Mail,
            ),
        );

        $this->service->deleteAddress($address);
        $this->projection->flush();

        self::assertNull(
            $this->projectedAddress(
                $member->lidnr,
                AddressTypes::Mail,
            ),
        );

        // Nothing to delete a second time.
        $this->service->deleteAddress($address);
        $this->projection->flush();
    }

    public function testDeleteMemberRemovesTheProjectedMember(): void
    {
        $member = $this->build->member();
        self::assertNotNull($this->projectedMember($member->lidnr));

        $this->service->deleteMember($member);
        $this->projection->flush();

        self::assertNull($this->projectedMember($member->lidnr));

        // A member the projection does not know is not an error.
        $this->service->deleteMember($member);
        $this->projection->flush();
    }

    public function testGenerateListsAddsTheSubscriptionsTheMemberHas(): void
    {
        $list = $this->mailingList('member-service-list');
        $member = $this->build->member();
        $membership = new RegisterMailingListMember();
        $membership->mailingList = $list;
        $member->addList($membership);

        $projectedMember = $this->projectedMember($member->lidnr);
        self::assertNotNull($projectedMember);

        $this->service->generateLists(
            $member,
            $projectedMember,
        );
        $this->projection->flush();

        $projected = $this->projectedMembership(
            $list->name,
            $member->email,
        );

        self::assertNotNull($projected);
        self::assertSame(
            $member->lidnr,
            $projected->member->lidnr,
        );
    }

    /**
     * A subscription entered against another address is not this member's subscription, so it is not projected onto
     * their record.
     */
    public function testGenerateListsIgnoresASubscriptionUnderAnotherAddress(): void
    {
        $list = $this->mailingList('member-service-other-address');
        $member = $this->build->member();

        $own = new RegisterMailingListMember();
        $own->mailingList = $list;
        $member->addList($own);

        $foreign = new RegisterMailingListMember();
        $foreign->mailingList = $list;
        $member->addList($foreign);
        $foreign->email = 'other@example.org';

        $projectedMember = $this->projectedMember($member->lidnr);
        self::assertNotNull($projectedMember);

        $this->service->generateLists(
            $member,
            $projectedMember,
        );
        $this->projection->flush();

        self::assertNotNull(
            $this->projectedMembership(
                $list->name,
                $member->email,
            ),
        );
        self::assertNull(
            $this->projectedMembership(
                $list->name,
                'other@example.org',
            ),
        );
    }

    /**
     * A subscription the register marked for removal is taken out of the projection, not written to it.
     */
    public function testASubscriptionToBeDeletedIsRemovedFromTheProjection(): void
    {
        $list = $this->mailingList('member-service-remove');
        $member = $this->build->member();
        $membership = new RegisterMailingListMember();
        $membership->mailingList = $list;
        $member->addList($membership);
        $this->register->persist($membership);
        $this->register->flush();

        self::assertNotNull(
            $this->projectedMembership(
                $list->name,
                $member->email,
            ),
        );

        $membership->toBeDeleted = true;
        $this->register->flush();

        self::assertNull(
            $this->projectedMembership(
                $list->name,
                $member->email,
            ),
        );
    }

    /**
     * The source's known limitation: the removal branch compares a mailing list name to a mailing list entity, so a
     * subscription that disappeared from the register is left in the projection.
     */
    public function testGenerateListsLeavesASubscriptionTheRegisterNoLongerHas(): void
    {
        $list = $this->mailingList('member-service-stale');
        $member = $this->build->member();
        $membership = new RegisterMailingListMember();
        $membership->mailingList = $list;
        $member->addList($membership);
        $this->register->persist($membership);
        $this->register->flush();

        $member->getMailingListMemberships()->removeElement($membership);

        $projectedMember = $this->projectedMember($member->lidnr);
        self::assertNotNull($projectedMember);

        $this->service->generateLists(
            $member,
            $projectedMember,
        );
        $this->projection->flush();

        self::assertNotNull(
            $this->projectedMembership(
                $list->name,
                $member->email,
            ),
        );
    }

    public function testGenerateListsThrowsWhenTheListIsMissingFromTheProjection(): void
    {
        $list = $this->mailingList('member-service-orphan');
        $member = $this->build->member();
        $membership = new RegisterMailingListMember();
        $membership->mailingList = $list;
        $member->addList($membership);

        $projectedList = $this->projection->getRepository(ProjectionMailingList::class)->find($list->name);
        self::assertNotNull($projectedList);
        $this->projection->remove($projectedList);
        $this->projection->flush();

        $projectedMember = $this->projectedMember($member->lidnr);
        self::assertNotNull($projectedMember);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIsOrContains('mailing list missing from the projection');

        $this->service->generateLists(
            $member,
            $projectedMember,
        );
    }

    private function address(
        RegisterMember $member,
        AddressTypes $type,
        string $street,
    ): RegisterAddress {
        $address = new RegisterAddress();
        $address->type = $type;
        $address->country = PostalRegions::Netherlands;
        $address->street = $street;
        $address->number = '1';
        $address->postalCode = '5612 AB';
        $address->city = 'Eindhoven';
        $address->phone = '+31 40 000 0000';
        $member->addAddress($address);

        $this->register->persist($address);
        $this->register->flush();

        return $address;
    }

    private function mailingList(string $name): RegisterMailingList
    {
        $list = new RegisterMailingList();
        $list->name = $name;
        $list->setNlDescription('Nederlandse omschrijving');
        $list->setEnDescription('English description');
        $list->onForm = true;
        $list->defaultSub = false;

        $this->register->persist($list);
        $this->register->flush();

        return $list;
    }

    private function projectedMember(int $lidnr): ?ProjectionMember
    {
        return $this->projection->getRepository(ProjectionMember::class)->find($lidnr);
    }

    private function projectedAddress(
        int $lidnr,
        AddressTypes $type,
    ): ?ProjectionAddress {
        return $this->projection->getRepository(ProjectionAddress::class)->find([
            'member' => $lidnr,
            'type' => $type,
        ]);
    }

    private function projectedMembership(
        string $list,
        ?string $email,
    ): ?ProjectionMailingListMember {
        self::assertNotNull($email);

        return $this->projection->getRepository(ProjectionMailingListMember::class)->find([
            'mailingList' => $list,
            'email' => $email,
        ]);
    }
}
