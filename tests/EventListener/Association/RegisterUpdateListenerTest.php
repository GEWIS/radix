<?php

declare(strict_types=1);

namespace App\Tests\EventListener\Association;

use App\Entity\Association\SubDecision\Abrogation as ProjectionAbrogation;
use App\Entity\Register\Address;
use App\Entity\Register\Decision;
use App\Entity\Register\Enums\MeetingTypes;
use App\Entity\Register\MailingList;
use App\Entity\Register\MailingListMember;
use App\Entity\Register\Meeting;
use App\Entity\Register\Member;
use App\Entity\Register\SubDecision\Abrogation as RegisterAbrogation;
use App\Entity\Register\SubDecision\Foundation;
use App\EventListener\Association\RegisterUpdateListener;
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
use App\Service\Association\SubDecisionService;
use App\Service\Scim\ScimGroupResolver;
use App\Service\Scim\ScimSyncDispatcher;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\PostPersistEventArgs;
use Doctrine\ORM\Event\PostUpdateEventArgs;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use stdClass;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The projection is derived state, written in the same request as the register. The listener stops the recursion that
 * flush would cause.
 */
#[AllowMockObjectsWithoutExpectations]
final class RegisterUpdateListenerTest extends TestCase
{
    private ProjectionState $state;

    private MeetingService&MockObject $meetingService;

    private MemberService&MockObject $memberService;

    private MiscService&MockObject $miscService;

    private SubDecisionService&MockObject $subDecisionService;

    private EntityManagerInterface&MockObject $emWeb;

    private MessageBusInterface&MockObject $messageBus;

    private LoggerInterface&MockObject $logger;

    private ScimSyncDispatcher $scimSync;

    protected function setUp(): void
    {
        $this->state = new ProjectionState();
        $this->meetingService = $this->createMock(MeetingService::class);
        $this->memberService = $this->createMock(MemberService::class);
        $this->miscService = $this->createMock(MiscService::class);
        $this->subDecisionService = $this->createMock(SubDecisionService::class);
        $this->emWeb = $this->createMock(EntityManagerInterface::class);
        $this->messageBus = $this->createMock(MessageBusInterface::class);
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->scimSync = new ScimSyncDispatcher(
            $this->messageBus,
            $this->createMock(MemberRepository::class),
            $this->createMock(GroupRepository::class),
            new ScimGroupResolver(
                $this->createMock(BodyRepository::class),
                $this->createMock(BodyMemberRepository::class),
                $this->createMock(BoardMemberRepository::class),
                $this->createMock(MemberRepository::class),
                $this->createMock(KeyholderRepository::class),
            ),
            true,
        );
    }

    public function testAnAddressIsProjected(): void
    {
        $this->memberService->expects(self::once())->method('generateAddress');

        $this->persist($this->entity(Address::class));
    }

    public function testAMemberIsProjected(): void
    {
        $member = $this->entity(Member::class);
        $member->lidnr = 8000;

        $this->memberService->expects(self::once())->method('generateMember');
        $lidnrs = [];
        $this->messageBus->method('dispatch')->willReturnCallback(
            static function (object $message) use (&$lidnrs): Envelope {
                if ($message instanceof SyncUserMessage) {
                    $lidnrs[] = $message->getLidnr();
                }

                return new Envelope($message);
            },
        );

        $this->persist($member);

        self::assertSame(
            [8000],
            $lidnrs,
        );
    }

    public function testAMeetingIsProjected(): void
    {
        $this->meetingService->expects(self::once())->method('generateMeeting');

        $this->persist($this->entity(Meeting::class));
    }

    public function testADecisionIsProjected(): void
    {
        $this->meetingService->expects(self::once())->method('generateDecision');

        $this->persist($this->entity(Decision::class));
    }

    public function testASubDecisionIsProjectedWithWhatItRelatesTo(): void
    {
        $decision = self::createStub(Decision::class);
        $decision->point = 1;
        $decision->number = 1;
        $decision->method('getMeetingType')->willReturn(MeetingTypes::BV);
        $decision->method('getMeetingNumber')->willReturn(1);

        $subDecision = new RegisterAbrogation();
        $subDecision->setDecision($decision);

        $foundation = self::createStub(Foundation::class);
        $foundation->method('getMeetingType')->willReturn(MeetingTypes::BV);
        $foundation->method('getMeetingNumber')->willReturn(1);
        $foundation->method('getDecisionPoint')->willReturn(1);
        $foundation->method('getDecisionNumber')->willReturn(1);
        $foundation->sequence = 1;
        $subDecision->foundation = $foundation;

        $projection = self::createStub(ProjectionAbrogation::class);

        $this->meetingService->method('generateSubDecision')->willReturn($projection);
        $this->subDecisionService->expects(self::once())->method('generateRelated')->with($projection);
        $this->emWeb->expects(self::once())->method('persist')->with($projection);
        $this->meetingService->expects(self::once())->method('refreshDecisionContent')->with($decision);
        $bodyHashes = [];
        $this->messageBus->method('dispatch')->willReturnCallback(
            static function (object $message) use (&$bodyHashes): Envelope {
                if ($message instanceof SyncGroupMessage) {
                    $bodyHashes[] = $message->getSourceKey();
                }

                return new Envelope($message);
            },
        );

        $this->persist($subDecision);

        self::assertSame(
            ['BV-1.1.1.1'],
            $bodyHashes,
        );
    }

    public function testAMailingListIsProjected(): void
    {
        $this->miscService->expects(self::once())->method('generateList');

        $this->persist($this->entity(MailingList::class));
    }

    public function testASubscriptionIsProjected(): void
    {
        $subscription = self::createStub(MailingListMember::class);
        $subscription->toBeDeleted = false;

        $this->miscService->expects(self::once())->method('generateListMembership');
        $this->miscService->expects(self::never())->method('deleteListMembership');

        $this->persist($subscription);
    }

    /**
     * A subscription on its way out is removed from the projection rather than written to it.
     */
    public function testASubscriptionOnItsWayOutIsRemovedFromTheProjection(): void
    {
        $subscription = self::createStub(MailingListMember::class);
        $subscription->toBeDeleted = true;

        $this->miscService->expects(self::once())->method('deleteListMembership');
        $this->miscService->expects(self::never())->method('generateListMembership');

        $this->persist($subscription);
    }

    public function testAnEntityTheProjectionDoesNotKnowIsIgnored(): void
    {
        $this->emWeb->expects(self::never())->method('flush');

        $this->persist(new stdClass());
    }

    public function testNothingIsProjectedWhileTheProjectionIsDisabled(): void
    {
        $this->state->disable();

        $this->memberService->expects(self::never())->method('generateMember');
        $this->messageBus->expects(self::never())->method('dispatch');

        $this->persist($this->entity(Member::class));
    }

    /**
     * Generating into the projection flushes it, and that flush reaches this listener again through the entities it
     * just wrote.
     */
    public function testAFlushDuringAProjectionDoesNotFlushAgain(): void
    {
        $this->state->beginProjecting();

        $this->emWeb->expects(self::never())->method('flush');
        $this->messageBus->expects(self::never())->method('dispatch');

        $this->persist($this->entity(Member::class));
    }

    /**
     * A broker that is down must not fail the register write: the dispatch throws, the listener
     * records it and the write stands. The nightly reconciliation is the recovery path.
     */
    public function testATransportOutageDoesNotFailTheRegisterWrite(): void
    {
        $member = $this->entity(Member::class);
        $member->lidnr = 8000;

        $this->memberService->expects(self::once())->method('generateMember');
        $this->messageBus->method('dispatch')
            ->willThrowException(new TransportException('The broker is down'));
        $this->logger->expects(self::once())->method('warning');

        $this->persist($member);
    }

    public function testAnUpdateIsProjectedLikeAPersist(): void
    {
        $member = $this->entity(Member::class);
        $member->lidnr = 8000;

        $this->memberService->expects(self::once())->method('generateMember');
        $lidnrs = [];
        $this->messageBus->method('dispatch')->willReturnCallback(
            static function (object $message) use (&$lidnrs): Envelope {
                if ($message instanceof SyncUserMessage) {
                    $lidnrs[] = $message->getLidnr();
                }

                return new Envelope($message);
            },
        );

        $listener = $this->listener();
        $listener->postUpdate(new PostUpdateEventArgs(
            $member,
            $this->emWeb,
        ));

        self::assertSame(
            [8000],
            $lidnrs,
        );
    }

    private function persist(object $entity): void
    {
        $this->listener()->postPersist(new PostPersistEventArgs($entity, $this->emWeb));
    }

    private function listener(): RegisterUpdateListener
    {
        return new RegisterUpdateListener(
            $this->state,
            $this->meetingService,
            $this->memberService,
            $this->miscService,
            $this->subDecisionService,
            $this->emWeb,
            $this->scimSync,
            $this->logger,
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
