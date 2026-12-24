<?php

declare(strict_types=1);

namespace App\Tests\EventListener\Association;

use App\Entity\Association\Body;
use App\Entity\Association\SubDecision\Abrogation as ProjectionAbrogation;
use App\Entity\Association\SubDecision\Annulment as ProjectionAnnulment;
use App\Entity\Register\Address;
use App\Entity\Register\Decision;
use App\Entity\Register\Enums\BodyTypes;
use App\Entity\Register\Enums\MeetingTypes;
use App\Entity\Register\Enums\MembershipTypes;
use App\Entity\Register\MailingList;
use App\Entity\Register\MailingListMember;
use App\Entity\Register\Meeting;
use App\Entity\Register\Member;
use App\Entity\Register\Membership;
use App\Entity\Register\SubDecision\Abrogation as RegisterAbrogation;
use App\Entity\Register\SubDecision\Annulment as RegisterAnnulment;
use App\Entity\Register\SubDecision\Foundation;
use App\Entity\User\Group;
use App\EventListener\Association\RegisterUpdateListener;
use App\Message\Scim\DeleteGroupMessage;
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
use App\Service\Scim\ScimGroupCatalog;
use App\Service\Scim\ScimGroupResolver;
use App\Service\Scim\ScimMemberGroups;
use App\Service\Scim\ScimSyncDispatcher;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\PostPersistEventArgs;
use Doctrine\ORM\Event\PostUpdateEventArgs;
use Doctrine\ORM\UnitOfWork;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use stdClass;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\MessageBusInterface;

use function array_filter;
use function array_values;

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

    private UnitOfWork&MockObject $unitOfWork;

    private ScimSyncDispatcher $scimSync;

    private BodyRepository&MockObject $bodyRepository;

    private BodyMemberRepository&MockObject $bodyMemberRepository;

    private GroupRepository&MockObject $groupRepository;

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
        $this->unitOfWork = $this->createMock(UnitOfWork::class);
        $this->emWeb->method('getUnitOfWork')->willReturn($this->unitOfWork);
        $this->bodyRepository = $this->createMock(BodyRepository::class);
        $this->bodyMemberRepository = $this->createMock(BodyMemberRepository::class);
        $this->groupRepository = $this->createMock(GroupRepository::class);
        $resolver = new ScimGroupResolver(
            $this->bodyRepository,
            $this->bodyMemberRepository,
            $this->createMock(BoardMemberRepository::class),
            $this->createMock(MemberRepository::class),
            $this->createMock(KeyholderRepository::class),
            new ScimGroupCatalog($this->bodyRepository),
        );
        $this->scimSync = new ScimSyncDispatcher(
            $this->messageBus,
            $resolver,
            new ScimMemberGroups(
                $resolver,
                $this->groupRepository,
            ),
            $this->bodyRepository,
            $this->bodyMemberRepository,
            $this->groupRepository,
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
        $foundation->bodyType = BodyTypes::Committee;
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
            [
                'BV-1.1.1.1',
                'BV-1.1.1.1:ChairSecretary',
            ],
            $bodyHashes,
        );
    }

    public function testAnnulmentOfAFoundationQueuesRemoteGroupDeletion(): void
    {
        $foundation = self::createStub(Foundation::class);
        $foundation->method('getMeetingType')->willReturn(MeetingTypes::BV);
        $foundation->method('getMeetingNumber')->willReturn(1);
        $foundation->method('getDecisionPoint')->willReturn(1);
        $foundation->method('getDecisionNumber')->willReturn(1);
        $foundation->sequence = 1;
        $foundation->bodyType = BodyTypes::Committee;

        $targetDecision = self::createStub(Decision::class);
        $targetDecision->method('getSubdecisions')->willReturn(new ArrayCollection([$foundation]));

        $body = self::createStub(Body::class);
        $this->bodyRepository->method('findByFoundationHash')->willReturn($body);
        $this->bodyMemberRepository->method('findFunctionsByBody')->willReturn([]);

        $group = new Group(
            'BODY_FOUNDATION',
            derived: true,
        );
        $group->sourceKey = 'BV-1.1.1.1';
        $group->scimId = 'remote-body';
        $this->groupRepository->method('findByBody')->willReturn([$group]);
        $this->groupRepository->method('findAncestorSourceKeys')->willReturn([]);

        $annulment = new RegisterAnnulment();
        $annulment->target = $targetDecision;
        $ownDecision = self::createStub(Decision::class);
        $ownDecision->point = 1;
        $ownDecision->number = 1;
        $ownDecision->method('getMeetingType')->willReturn(MeetingTypes::BV);
        $ownDecision->method('getMeetingNumber')->willReturn(1);
        $annulment->setDecision($ownDecision);

        $projection = self::createStub(ProjectionAnnulment::class);
        $this->meetingService->method('generateSubDecision')->willReturn($projection);
        $this->subDecisionService->expects(self::once())->method('generateRelated')->with($projection);
        $this->emWeb->expects(self::once())->method('flush');

        $messages = [];
        $this->messageBus->method('dispatch')->willReturnCallback(
            static function (object $message) use (&$messages): Envelope {
                $messages[] = $message;

                return new Envelope($message);
            },
        );

        $this->persist($annulment);

        $deleted = array_values(array_filter(
            $messages,
            static fn (object $message): bool => $message instanceof DeleteGroupMessage,
        ));
        self::assertEquals(
            [new DeleteGroupMessage('remote-body')],
            $deleted,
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

    public function testAHiddenChangeResyncsTheMemberAndItsOldAndNewGroups(): void
    {
        $member = $this->entity(Member::class);
        $member->lidnr = 8000;
        $this->unitOfWork->method('getEntityChangeSet')->willReturn([
            'hidden' => [
                false,
                true,
            ],
        ]);

        $this->memberService->expects(self::once())->method('generateMember');
        $messages = [];
        $this->messageBus->method('dispatch')->willReturnCallback(
            static function (object $message) use (&$messages): Envelope {
                $messages[] = $message;

                return new Envelope($message);
            },
        );

        $this->listener()->postUpdate(new PostUpdateEventArgs($member, $this->emWeb));

        $sync = array_values(array_filter(
            $messages,
            static fn (object $message): bool => $message instanceof SyncUserMessage,
        ));
        self::assertCount(
            1,
            $sync,
        );
        self::assertNotNull($sync[0]->getResyncGroupKeys());
        self::assertContains(
            'current',
            $sync[0]->getResyncGroupKeys(),
        );
        self::assertContains(
            'recent',
            $sync[0]->getResyncGroupKeys(),
        );
    }

    public function testAnIrrelevantMemberChangeDoesNotResyncGroups(): void
    {
        $member = $this->entity(Member::class);
        $member->lidnr = 8000;
        $this->unitOfWork->method('getEntityChangeSet')->willReturn([
            'firstName' => [
                'Old',
                'New',
            ],
        ]);

        $messages = [];
        $this->messageBus->method('dispatch')->willReturnCallback(
            static function (object $message) use (&$messages): Envelope {
                $messages[] = $message;

                return new Envelope($message);
            },
        );

        $this->listener()->postUpdate(new PostUpdateEventArgs($member, $this->emWeb));

        self::assertCount(
            1,
            $messages,
        );
        self::assertInstanceOf(
            SyncUserMessage::class,
            $messages[0],
        );
        self::assertNull($messages[0]->getResyncGroupKeys());
    }

    public function testAMembershipChangeResyncsTheMemberAndItsGroups(): void
    {
        $registerMember = $this->entity(Member::class);
        $registerMember->lidnr = 8000;
        $membership = new Membership(
            $registerMember,
            MembershipTypes::Ordinary,
        );

        $this->memberService->expects(self::once())->method('generateMember')->with($registerMember);
        $messages = [];
        $this->messageBus->method('dispatch')->willReturnCallback(
            static function (object $message) use (&$messages): Envelope {
                $messages[] = $message;

                return new Envelope($message);
            },
        );

        $this->persist($membership);

        self::assertCount(
            1,
            $messages,
        );
        self::assertInstanceOf(
            SyncUserMessage::class,
            $messages[0],
        );
        self::assertSame(
            8000,
            $messages[0]->getLidnr(),
        );
        self::assertNotNull($messages[0]->getResyncGroupKeys());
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
