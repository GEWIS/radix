<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service\Register;

use App\Entity\Register\Enums\InstallationFunctions;
use App\Entity\Register\Enums\MembershipTypes;
use App\Entity\Register\Enums\Studies;
use App\Entity\Register\Member as MemberModel;
use App\Service\Register\Member;
use App\Tests\Support\RegisterBuilder;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * What happens to a member over time: the membership being extended, and the member being taken out of the register.
 */
#[CoversClass(Member::class)]
class MemberTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private Member $memberService;
    private RegisterBuilder $build;

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();

        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->memberService = self::getContainer()->get(Member::class);
        $this->build = new RegisterBuilder($this->entityManager);
    }

    /**
     * A membership is extended to the end of the association year that follows the one it runs out in, never by a
     * year from today.
     */
    public function testExtendingRunsToTheEndOfTheNextAssociationYear(): void
    {
        $member = $this->build->member(
            MembershipTypes::Ordinary,
            '2025-08-01',
            '2026-07-01',
        );

        self::assertSame(
            '2027-07-01',
            $this->memberService->getExtendedExpiration($member)->format('Y-m-d'),
        );
    }

    /**
     * The new period starts where the old one ended, so the two together are one unbroken membership.
     */
    public function testExtendingAddsAPeriodStartingWhereTheLastOneEnded(): void
    {
        $member = $this->build->member(
            MembershipTypes::Ordinary,
            '2025-08-01',
            '2026-07-01',
        );

        $extended = $this->memberService->expiration($member);
        $this->entityManager->flush();

        $added = $member->getLastMembership();

        self::assertNotNull($extended);
        self::assertCount(
            2,
            $member->getMemberships(),
        );
        self::assertNotNull($added);
        self::assertSame(
            '2026-07-01',
            $added->getStartDate()->format('Y-m-d'),
        );
        self::assertSame(
            '2027-07-01',
            $added->endDate->format('Y-m-d'),
        );
    }

    /**
     * Nothing points at a plain member, so there is nothing to keep and the member is removed.
     */
    public function testRemovesAMemberThatNothingRefersTo(): void
    {
        $member = $this->build->member();
        $lidnr = $member->lidnr;

        self::assertTrue($this->memberService->canRemove($member));

        $this->memberService->remove($member);
        $this->entityManager->flush();
        $this->entityManager->clear();

        self::assertNull($this->entityManager->getRepository(MemberModel::class)->find($lidnr));
    }

    /**
     * A member who appears in the decisions cannot be deleted without leaving a gap in the historical record, so
     * they are stripped of everything personal and kept.
     */
    public function testStripsRatherThanRemovesAMemberTheDecisionsReferTo(): void
    {
        $meeting = $this->build->meeting();
        $member = $this->build->member();
        $this->build->install(
            $meeting,
            $this->build->foundOrgan(
                $meeting,
                'KTC',
            ),
            $member,
            InstallationFunctions::Member,
        );
        $lidnr = $member->lidnr;

        self::assertFalse($this->memberService->canRemove($member));

        $this->memberService->remove($member);
        $this->entityManager->flush();
        $this->entityManager->clear();

        $kept = $this->entityManager->getRepository(MemberModel::class)->find($lidnr);

        self::assertNotNull($kept);
        self::assertTrue($kept->deleted);
        self::assertTrue($kept->hidden);
        self::assertNull($kept->email);
        self::assertNull($kept->studentNumber);
        self::assertSame(
            Studies::Unknown,
            $kept->study,
        );
        self::assertSame(
            '0001-01-01',
            $kept->birth->format('Y-m-d'),
        );
    }

    /**
     * The unattended sweep: gone if every membership ended on or before the date, kept otherwise.
     */
    public function testSweepsOutOnlyTheMembersWhoseMembershipHadRunOut(): void
    {
        $expired = $this->build->member(
            MembershipTypes::Ordinary,
            '2019-08-01',
            '2020-07-01',
        );
        $current = $this->build->member();
        $expiredLidnr = $expired->lidnr;
        $currentLidnr = $current->lidnr;

        $this->memberService->removeExpiredMembers(new DateTimeImmutable('2020-07-01'));
        $this->entityManager->flush();
        $this->entityManager->clear();

        $repository = $this->entityManager->getRepository(MemberModel::class);

        self::assertNull($repository->find($expiredLidnr));
        self::assertNotNull($repository->find($currentLidnr));
    }
}
