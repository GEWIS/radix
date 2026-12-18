<?php

declare(strict_types=1);

namespace App\Tests\EventListener\Association;

use App\Entity\Association\Body;
use App\Entity\Association\SubDecision\Foundation;
use App\Entity\Register\Address;
use App\Entity\Register\Decision;
use App\Entity\Register\Enums\InstallationFunctions;
use App\Entity\Register\MailingList;
use App\Entity\Register\MailingListMember;
use App\Entity\Register\Meeting;
use App\Entity\Register\Member;
use App\EventListener\Association\RegisterDeletionListener;
use App\Message\Scim\SyncGroupMessage;
use App\Message\Scim\SyncUserMessage;
use App\Repository\Association\BoardMemberRepository;
use App\Repository\Association\BodyMemberRepository;
use App\Repository\Association\BodyRepository;
use App\Repository\Association\KeyholderRepository;
use App\Repository\Association\MemberRepository;
use App\Repository\User\GroupRepository;
use App\Service\Association\MeetingService;
use App\Service\Association\MemberService;
use App\Service\Association\MiscService;
use App\Service\Association\ProjectionState;
use App\Service\Scim\ScimGroupResolver;
use App\Service\Scim\ScimSyncDispatcher;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\PreRemoveEventArgs;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;
use stdClass;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\MessageBusInterface;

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

    private MessageBusInterface&MockObject $messageBus;

    private BodyRepository&MockObject $bodyRepository;

    private BodyMemberRepository&MockObject $bodyMemberRepository;

    private LoggerInterface&MockObject $logger;

    private ScimSyncDispatcher $scimSync;

    private bool $expectsFlush = true;

    protected function setUp(): void
    {
        $this->state = new ProjectionState();
        $this->meetingService = $this->createMock(MeetingService::class);
        $this->memberService = $this->createMock(MemberService::class);
        $this->miscService = $this->createMock(MiscService::class);
        $this->emWeb = $this->createMock(EntityManagerInterface::class);
        $this->messageBus = $this->createMock(MessageBusInterface::class);
        $this->bodyRepository = $this->createMock(BodyRepository::class);
        $this->bodyMemberRepository = $this->createMock(BodyMemberRepository::class);
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->scimSync = new ScimSyncDispatcher(
            $this->messageBus,
            $this->createMock(MemberRepository::class),
            $this->createMock(GroupRepository::class),
            new ScimGroupResolver(
                $this->bodyRepository,
                $this->bodyMemberRepository,
                $this->createMock(BoardMemberRepository::class),
                $this->createMock(MemberRepository::class),
                $this->createMock(KeyholderRepository::class),
            ),
            true,
        );
    }

    public function testAnAddressIsRemovedFromTheProjection(): void
    {
        $this->memberService->expects(self::once())->method('deleteAddress');

        $this->remove($this->entity(Address::class));
    }

    public function testAMemberIsRemovedFromTheProjection(): void
    {
        $member = $this->entity(Member::class);
        $member->lidnr = 8000;

        $this->memberService->expects(self::once())->method('deleteMember');

        $groupKeys = [];
        $userLidnrs = [];
        $this->messageBus
            ->method('dispatch')
            ->willReturnCallback(static function (object $message) use (&$groupKeys, &$userLidnrs): Envelope {
                if ($message instanceof SyncGroupMessage) {
                    $groupKeys[] = $message->getSourceKey();
                }

                if ($message instanceof SyncUserMessage) {
                    $userLidnrs[] = $message->getLidnr();
                }

                return new Envelope($message);
            });

        $this->remove($member);

        // The account of a member the register no longer holds is the reconciliation's job, from
        // the source's own listing: no user sync is dispatched. The groups the member was in are
        // synced so the member is removed from them at once.
        self::assertSame(
            [],
            $userLidnrs,
        );
        self::assertContains(
            'current',
            $groupKeys,
        );
        self::assertContains(
            'recent',
            $groupKeys,
        );
    }

    /**
     * The member's body and function refs are only readable while the projection still contains
     * the member: deleteMember is what strips them. The refs here run through the body-member
     * repository, and the test empties it when the member is removed, so a listener that read the
     * refs after the removal would miss them and dispatch the body groups to nothing.
     */
    public function testTheMemberGroupRefsAreReadBeforeTheMemberIsRemoved(): void
    {
        $member = $this->entity(Member::class);
        $member->lidnr = 8000;

        // phpstan loses writes through by-reference captures, so the flag lives on an object.
        $state = new class {
            public bool $stripped = false;
        };
        $this->bodyMemberRepository
            ->method('findCurrentFunctionRefsForMember')
            ->willReturnCallback(static function () use ($state): array {
                return $state->stripped
                    ? []
                    : [
                        [
                            'bodyId' => 5,
                            'function' => InstallationFunctions::Chair,
                        ],
                    ];
            });
        $this->bodyRepository
            ->expects(self::once())
            ->method('find')
            ->with(5)
            ->willReturn($this->anBody('BV-142.2.1.1'));

        $this->memberService
            ->method('deleteMember')
            ->willReturnCallback(static function () use ($state): void {
                $state->stripped = true;
            });

        $groupKeys = [];
        $this->messageBus
            ->method('dispatch')
            ->willReturnCallback(static function (object $message) use (&$groupKeys): Envelope {
                if ($message instanceof SyncGroupMessage) {
                    $groupKeys[] = $message->getSourceKey();
                }

                return new Envelope($message);
            });

        $this->remove($member);

        self::assertContains(
            'BV-142.2.1.1',
            $groupKeys,
        );
        self::assertContains(
            'BV-142.2.1.1:Voorzitter',
            $groupKeys,
        );
    }

    /**
     * A broker that is down must not fail the register removal: the dispatches throw, the
     * listener records it and the removal stands. The nightly reconciliation is the recovery path.
     */
    public function testATransportOutageDoesNotFailTheRegisterRemoval(): void
    {
        $member = $this->entity(Member::class);
        $member->lidnr = 8000;

        $this->memberService->expects(self::once())->method('deleteMember');
        $this->messageBus->method('dispatch')
            ->willThrowException(new TransportException('The broker is down'));
        $this->logger->expects(self::once())->method('warning');

        $this->remove($member);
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
        $this->messageBus->expects(self::never())->method('dispatch');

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
            $this->scimSync,
            $this->logger,
        );
    }

    private function anBody(
        string $foundationHash,
    ): Body {
        $foundation = self::createStub(Foundation::class);
        $foundation->method('getHash')->willReturn($foundationHash);

        $body = self::createStub(Body::class);
        $body->foundation = $foundation;

        return $body;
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
