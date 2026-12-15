<?php

declare(strict_types=1);

namespace App\Tests\EventListener\Association;

use App\Entity\Register\Address;
use App\Entity\Register\Decision;
use App\Entity\Register\MailingList;
use App\Entity\Register\MailingListMember;
use App\Entity\Register\Meeting;
use App\Entity\Register\Member;
use App\EventListener\Association\RegisterDeletionListener;
use App\Service\Association\MeetingService;
use App\Service\Association\MemberService;
use App\Service\Association\MiscService;
use App\Service\Association\ProjectionState;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\PreRemoveEventArgs;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;

/**
 * A register record is removed from the projection before deletion, while its relations are still readable.
 */
#[AllowMockObjectsWithoutExpectations]
final class RegisterDeletionListenerTest extends TestCase
{
    private ProjectionState $state;

    private MeetingService&MockObject $meetingService;

    private MemberService&MockObject $memberService;

    private MiscService&MockObject $miscService;

    private EntityManagerInterface&MockObject $emWeb;

    private bool $expectsFlush = true;

    protected function setUp(): void
    {
        $this->state = new ProjectionState();
        $this->meetingService = $this->createMock(MeetingService::class);
        $this->memberService = $this->createMock(MemberService::class);
        $this->miscService = $this->createMock(MiscService::class);
        $this->emWeb = $this->createMock(EntityManagerInterface::class);
    }

    public function testAnAddressIsRemovedFromTheProjection(): void
    {
        $this->memberService->expects(self::once())->method('deleteAddress');

        $this->remove($this->entity(Address::class));
    }

    public function testAMemberIsRemovedFromTheProjection(): void
    {
        $this->memberService->expects(self::once())->method('deleteMember');

        $this->remove($this->entity(Member::class));
    }

    /**
     * Nothing removes a meeting, and the effect on its projected decisions is undefined, so the removal is refused.
     */
    public function testRemovingAMeetingIsRefused(): void
    {
        $this->expectsFlush = false;
        $this->expectException(RuntimeException::class);

        $this->remove($this->entity(Meeting::class));
    }

    public function testADecisionIsRemovedFromTheProjection(): void
    {
        $this->meetingService->expects(self::once())->method('deleteDecision');

        $this->remove($this->entity(Decision::class));
    }

    public function testAMailingListIsRemovedFromTheProjection(): void
    {
        $this->miscService->expects(self::once())->method('deleteList');

        $this->remove($this->entity(MailingList::class));
    }

    public function testASubscriptionIsRemovedFromTheProjection(): void
    {
        $this->miscService->expects(self::once())->method('deleteListMembership');

        $this->remove($this->entity(MailingListMember::class));
    }

    public function testAnEntityTheProjectionDoesNotKnowIsIgnored(): void
    {
        $this->expectsFlush = false;

        $this->remove(new stdClass());
    }

    public function testNothingIsRemovedWhileTheProjectionIsDisabled(): void
    {
        $this->expectsFlush = false;
        $this->state->disable();

        $this->memberService->expects(self::never())->method('deleteMember');

        $this->remove($this->entity(Member::class));
    }

    private function remove(object $entity): void
    {
        $this->listener()->preRemove(new PreRemoveEventArgs($entity, $this->emWeb));
    }

    private function listener(): RegisterDeletionListener
    {
        $this->emWeb->expects($this->expectsFlush ? self::once() : self::never())->method('flush');

        return new RegisterDeletionListener(
            $this->state,
            $this->meetingService,
            $this->memberService,
            $this->miscService,
            $this->emWeb,
        );
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private function entity(string $class): object
    {
        return self::createStub($class);
    }
}
