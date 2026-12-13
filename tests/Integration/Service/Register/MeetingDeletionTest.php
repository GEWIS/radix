<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service\Register;

use App\Entity\Register\Enums\InstallationFunctions;
use App\Exception\Register\DecisionNamesDeletedMember;
use App\Service\Register\Meeting;
use App\Tests\Support\RegisterBuilder;
use Doctrine\ORM\EntityManagerInterface;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * What removing a decision from the register is allowed to delete with it.
 *
 * Every write is rolled back by dama/doctrine-test-bundle, so the seed these decisions are added to survives the run.
 */
#[CoversClass(Meeting::class)]
class MeetingDeletionTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private Meeting $meetingService;
    private RegisterBuilder $build;

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();

        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->meetingService = self::getContainer()->get(Meeting::class);
        $this->build = new RegisterBuilder($this->entityManager);
    }

    /**
     * A deleted member's record is kept for the decisions that name them, so removing one of those decisions is a
     * correction to be made deliberately rather than the side effect of tidying a meeting.
     */
    public function testRefusesToDeleteADecisionThatNamesADeletedMember(): void
    {
        $meeting = $this->build->meeting();
        $foundation = $this->build->foundOrgan($meeting);

        $member = $this->build->member();
        $member->deleted = true;

        $installation = $this->build->install(
            $this->build->meeting(date: '2026-10-01'),
            $foundation,
            $member,
            InstallationFunctions::Chair,
        );
        $this->entityManager->flush();

        $decision = $installation->decision;

        $this->expectException(DecisionNamesDeletedMember::class);

        $this->meetingService->deleteDecision(
            $decision->getMeetingType(),
            $decision->getMeetingNumber(),
            $decision->point,
            $decision->number,
        );
    }

    /**
     * The same decision comes out again as soon as the member it names is on the record like any other.
     */
    public function testDeletesADecisionThatNamesAMemberWhoIsNotDeleted(): void
    {
        $meeting = $this->build->meeting();
        $foundation = $this->build->foundOrgan($meeting);

        $installation = $this->build->install(
            $this->build->meeting(date: '2026-10-01'),
            $foundation,
            $this->build->member(),
            InstallationFunctions::Chair,
        );

        $decision = $installation->decision;

        self::assertTrue($this->meetingService->deleteDecision(
            $decision->getMeetingType(),
            $decision->getMeetingNumber(),
            $decision->point,
            $decision->number,
        ));
    }
}
