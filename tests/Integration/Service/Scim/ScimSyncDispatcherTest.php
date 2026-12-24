<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service\Scim;

use App\Entity\Association\AssociationYear;
use App\Entity\Association\Body;
use App\Entity\Association\SubDecision\Foundation as DecisionFoundation;
use App\Entity\Register\Enums\InstallationFunctions;
use App\Entity\Register\SubDecision;
use App\Entity\Register\SubDecision\Board\Discharge as RegisterBoardDischarge;
use App\Entity\Register\SubDecision\Board\Installation as RegisterBoardInstallation;
use App\Entity\Register\SubDecision\Board\Release as RegisterBoardRelease;
use App\Entity\Register\SubDecision\Installation as RegisterInstallation;
use App\Entity\Register\SubDecision\Key\Granting as RegisterKeyGranting;
use App\Entity\Register\SubDecision\Key\Withdrawal as RegisterKeyWithdrawal;
use App\Entity\User\Enums\ScimGroupStatus;
use App\Entity\User\Group;
use App\Message\Scim\DeleteGroupMessage;
use App\Message\Scim\SyncGroupMessage;
use App\Repository\Association\BodyMemberRepository;
use App\Repository\Association\BodyRepository;
use App\Repository\Association\MemberRepository;
use App\Repository\User\GroupRepository;
use App\Service\Scim\ScimGroupKey;
use App\Service\Scim\ScimGroupResolver;
use App\Service\Scim\ScimMemberGroups;
use App\Service\Scim\ScimSyncDispatcher;
use App\Tests\Integration\DatabaseTestCase;
use App\Tests\Support\BuildsScimAdministration;
use App\Tests\Support\RegisterBuilder;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

use function array_filter;
use function array_map;
use function array_values;
use function count;
use function sprintf;

/**
 * The register writes the dispatcher reacts to: a key grant or withdrawal dispatches the fixed
 * keyholders group, a board installation the current and recent groups plus the group of the
 * board function it fills, and every message contains the group's source key.
 */
#[CoversClass(ScimSyncDispatcher::class)]
final class ScimSyncDispatcherTest extends DatabaseTestCase
{
    use BuildsScimAdministration;

    public function testAKeyGrantingDispatchesTheKeyholdersGroup(): void
    {
        $granting = self::register()->getRepository(RegisterKeyGranting::class)->findOneBy([]);
        self::assertNotNull($granting);

        $dispatched = $this->dispatchFor($granting);

        self::assertCount(
            1,
            $dispatched,
        );
        self::assertInstanceOf(
            SyncGroupMessage::class,
            $dispatched[0],
        );
        self::assertSame(
            ScimGroupStatus::Keyholders->value,
            $dispatched[0]->getSourceKey(),
        );
    }

    public function testABoardInstallationDispatchesTheBoardDropsAndItsFunction(): void
    {
        $installation = self::register()->getRepository(RegisterBoardInstallation::class)->findOneBy([]);
        self::assertNotNull($installation);

        $dispatched = $this->dispatchFor($installation);

        $boardKeys = [
            ScimGroupKey::BOARD_CURRENT,
            ScimGroupKey::BOARD_RECENT,
            ScimGroupKey::boardFunctionKey($installation->function),
            (string) (
                AssociationYear::fromDate($installation->date)->getYear()
                - ScimGroupKey::FOUNDING_FIRST_YEAR
            ),
        ];
        $boardMessages = array_filter(
            $dispatched,
            static fn (object $message): bool => $message instanceof SyncGroupMessage,
        );
        self::assertCount(
            count($boardKeys),
            $boardMessages,
        );
        self::assertSame(
            $boardKeys,
            array_map(
                static fn (SyncGroupMessage $message): string => $message->getSourceKey(),
                array_values($boardMessages),
            ),
        );
    }

    public function testAnOrganInstallationDispatchesItsBodyAndFunctionGroups(): void
    {
        $installation = null;
        foreach (self::register()->getRepository(RegisterInstallation::class)->findAll() as $candidate) {
            if (InstallationFunctions::Chair === $candidate->function) {
                $installation = $candidate;

                break;
            }
        }

        self::assertNotNull($installation);

        $dispatched = $this->dispatchFor($installation);

        $hash = $this->foundationKey($installation);
        $functionKey = ScimGroupKey::bodyFunctionKey(
            $hash,
            InstallationFunctions::Chair,
        );
        $expected = [
            $hash,
        ];
        if ($installation->foundation->bodyType->allowsInactiveMembers()) {
            $expected[] = $hash . ScimGroupKey::BODY_ACTIVE_SUFFIX;
        }

        $expected[] = $hash . ScimGroupKey::BODY_CHAIR_SECRETARY_SUFFIX;
        $expected[] = $functionKey;

        self::assertSame(
            $expected,
            array_map(
                static fn (object $message): string => $message instanceof SyncGroupMessage
                    ? $message->getSourceKey()
                    : '',
                $dispatched,
            ),
        );
    }

    public function testAnOrganInstallationOfTheMemberFunctionDispatchesOnlyTheBodyGroup(): void
    {
        $installation = null;
        foreach (self::register()->getRepository(RegisterInstallation::class)->findAll() as $candidate) {
            if (InstallationFunctions::Member === $candidate->function) {
                $installation = $candidate;

                break;
            }
        }

        self::assertNotNull($installation);

        $dispatched = $this->dispatchFor($installation);

        $groupMessages = array_values(array_filter(
            $dispatched,
            static fn (object $message): bool => $message instanceof SyncGroupMessage,
        ));
        $hash = $this->foundationKey($installation);
        $expected = [
            $hash,
        ];
        if ($installation->foundation->bodyType->allowsInactiveMembers()) {
            $expected[] = $hash . ScimGroupKey::BODY_ACTIVE_SUFFIX;
        }

        self::assertSame(
            $expected,
            array_map(
                static fn (SyncGroupMessage $message): string => $message->getSourceKey(),
                $groupMessages,
            ),
        );
    }

    public function testAKeyWithdrawalDispatchesTheKeyholdersGroup(): void
    {
        $withdrawal = self::register()->getRepository(RegisterKeyWithdrawal::class)->findOneBy([]);
        self::assertNotNull($withdrawal);

        $dispatched = $this->dispatchFor($withdrawal);

        self::assertCount(
            1,
            $dispatched,
        );
        self::assertInstanceOf(
            SyncGroupMessage::class,
            $dispatched[0],
        );
        self::assertSame(
            ScimGroupStatus::Keyholders->value,
            $dispatched[0]->getSourceKey(),
        );
    }

    public function testABoardReleaseDispatchesTheBoardDropsAndThePlusGroup(): void
    {
        $release = self::register()->getRepository(RegisterBoardRelease::class)->findOneBy([]);
        self::assertNotNull($release);

        $dispatched = $this->dispatchFor($release);

        // A release moves the members to the released-but-undischarged Plus group of the
        // function they held, and changes the ordinary function group as well.
        $functionKey = ScimGroupKey::boardFunctionKey(
            $release->installation->function,
        );

        self::assertSame(
            [
                ScimGroupKey::BOARD_CURRENT,
                ScimGroupKey::BOARD_RECENT,
                $functionKey,
                $functionKey . ScimGroupKey::BOARD_FUNCTION_PLUS_SUFFIX,
            ],
            $this->sourceKeys($dispatched),
        );
    }

    public function testABoardDischargeDispatchesBothFunctionGroups(): void
    {
        $discharge = self::register()->getRepository(RegisterBoardDischarge::class)->findOneBy([]);
        self::assertNotNull($discharge);

        $dispatched = $this->dispatchFor($discharge);

        // A discharge empties both the current and the Plus group of the function.
        $functionKey = ScimGroupKey::boardFunctionKey(
            $discharge->installation->function,
        );

        self::assertSame(
            [
                ScimGroupKey::BOARD_CURRENT,
                ScimGroupKey::BOARD_RECENT,
                $functionKey,
                $functionKey . ScimGroupKey::BOARD_FUNCTION_PLUS_SUFFIX,
            ],
            $this->sourceKeys($dispatched),
        );
    }

    public function testAnInactiveMemberInstallationDispatchesTheInactiveGroup(): void
    {
        $installation = null;
        foreach (self::register()->getRepository(RegisterInstallation::class)->findAll() as $candidate) {
            if (InstallationFunctions::InactiveMember === $candidate->function) {
                $installation = $candidate;

                break;
            }
        }

        self::assertNotNull(
            $installation,
            'The seed must have an inactive member installation.',
        );

        $dispatched = $this->dispatchFor($installation);

        $hash = $this->foundationKey($installation);
        self::assertSame(
            [
                $hash,
                $hash . ScimGroupKey::BODY_INACTIVE_SUFFIX,
            ],
            $this->sourceKeys($dispatched),
        );
    }

    /**
     * An annulment reverts the projection of its target decision, so it dispatches the target's
     * foundations and function groups, walked through the target's own subdecisions, and the two
     * board groups.
     */
    public function testAnAnnulmentDispatchesTheFoundationsAndFunctionsOfItsTarget(): void
    {
        $build = new RegisterBuilder(self::register());
        $meeting = $build->meeting();
        $foundation = $build->foundBody(
            $meeting,
            'PRB',
            'Probleemcommissie',
        );
        $installation = $build->install(
            $meeting,
            $foundation,
            $build->member(),
            InstallationFunctions::Chair,
        );
        $annulment = $build->annul(
            $meeting,
            $installation->decision,
        );

        $dispatched = $this->dispatchFor($annulment);

        $hash = DecisionFoundation::hashFor(
            $foundation->getMeetingType()->value,
            $foundation->getMeetingNumber(),
            $foundation->getDecisionPoint(),
            $foundation->getDecisionNumber(),
            $foundation->sequence,
        );

        self::assertSame(
            [
                $hash,
                $hash . ScimGroupKey::BODY_CHAIR_SECRETARY_SUFFIX,
                ScimGroupKey::bodyFunctionKey(
                    $hash,
                    InstallationFunctions::Chair,
                ),
            ],
            $this->sourceKeys($dispatched),
        );
    }

    public function testAnAbrogationDispatchesEveryHistoricalBodyFunctionGroup(): void
    {
        $build = new RegisterBuilder(self::register());
        $meeting = $build->meeting();
        $foundation = $build->foundBody(
            $meeting,
            'ABR',
            'Afdelingscommissie',
        );
        $build->install(
            $meeting,
            $foundation,
            $build->member(),
            InstallationFunctions::Chair,
        );
        $abrogation = $build->abrogate(
            $meeting,
            $foundation,
        );

        $dispatched = $this->dispatchFor($abrogation);

        $hash = DecisionFoundation::hashFor(
            $foundation->getMeetingType()->value,
            $foundation->getMeetingNumber(),
            $foundation->getDecisionPoint(),
            $foundation->getDecisionNumber(),
            $foundation->sequence,
        );

        self::assertSame(
            [
                $hash,
                $hash . ScimGroupKey::BODY_CHAIR_SECRETARY_SUFFIX,
                ScimGroupKey::bodyFunctionKey(
                    $hash,
                    InstallationFunctions::Chair,
                ),
            ],
            $this->sourceKeys($dispatched),
        );
    }

    public function testRemovingABodyPlansRemoteGroupDeletionAndContainerResync(): void
    {
        $build = new RegisterBuilder(self::register());
        $meeting = $build->meeting();
        $foundation = $build->foundBody(
            $meeting,
            'DEL',
            'Te verwijderen commissie',
        );
        $hash = DecisionFoundation::hashFor(
            $foundation->getMeetingType()->value,
            $foundation->getMeetingNumber(),
            $foundation->getDecisionPoint(),
            $foundation->getDecisionNumber(),
            $foundation->sequence,
        );

        $body = self::getContainer()->get(BodyRepository::class)->findByFoundationHash($hash);
        self::assertNotNull($body);
        $bodyGroup = new Group('BODY_DEL');
        $bodyGroup->sourceKey = $hash;
        $bodyGroup->body = $body;
        $bodyGroup->scimId = 'remote-body-deleted';
        $this->entityManager->persist($bodyGroup);
        $this->entityManager->flush();

        $parent = $this->aCustomGroup(
            null,
            'GROUP_PARENT',
        );
        $parent->addNestedGroup($bodyGroup);
        $this->entityManager->flush();

        $bodyGroupId = $bodyGroup->id;
        self::assertNotNull($bodyGroupId);
        $dispatched = [];
        $dispatcher = $this->dispatcher($dispatched);

        $plan = $dispatcher->bodyRemovalPlanForDecision($foundation->decision);
        $dispatcher->bodyGroupsRemoved($plan);

        self::assertContains(
            'remote-body-deleted',
            $plan['deleteRemoteIds'],
        );
        self::assertContains(
            (string) $parent->sourceKey,
            $plan['ancestorKeys'],
        );
        self::assertEquals(
            [
                new DeleteGroupMessage('remote-body-deleted'),
                new SyncGroupMessage((string) $parent->sourceKey),
            ],
            $dispatched,
        );
    }

    /**
     * The refs a member's user sync resyncs: the derived groups the projection places the member
     * in, the custom groups their stored memberships name, and the groups those compose.
     */
    public function testRefsForMemberReturnsDerivedCustomAndAncestorKeys(): void
    {
        $body = self::getContainer()->get(BodyRepository::class)->findAll()[0];
        self::assertInstanceOf(
            Body::class,
            $body,
        );
        $member = self::getContainer()->get(MemberRepository::class)->find(8025);
        self::assertNotNull($member);

        $child = $this->aCustomGroup(
            $body,
            'Child study group',
        );
        $child->addMember($member);
        $this->entityManager->flush();

        $parent = $this->aCustomGroup(
            $body,
            'Parent study group',
        );
        $parent->addNestedGroup($child);
        $this->entityManager->flush();

        $unused = [];
        $refs = $this->dispatcher($unused)->refsForMember(8025);

        // The derived groups of the seed's board chair: the board groups and the status groups.
        self::assertContains(
            'current',
            $refs,
        );
        self::assertContains(
            'recent',
            $refs,
        );
        self::assertContains(
            'members',
            $refs,
        );

        // The custom group their stored membership names, and the group that contains it.
        self::assertContains(
            (string) $child->sourceKey,
            $refs,
        );
        self::assertContains(
            (string) $parent->sourceKey,
            $refs,
        );
    }

    /**
     * The register manager: the subdecisions the dispatcher reacts to are stored on it.
     */
    private static function register(): EntityManagerInterface
    {
        $register = self::getContainer()->get('doctrine')->getManager('register');
        self::assertInstanceOf(
            EntityManagerInterface::class,
            $register,
        );

        return $register;
    }

    /**
     * @return list<object>
     */
    private function dispatchFor(SubDecision $subDecision): array
    {
        $dispatched = [];
        $this->dispatcher($dispatched)->subDecisionChanged($subDecision);

        return $dispatched;
    }

    /**
     * @param list<object> $dispatched collected by reference
     */
    private function dispatcher(array &$dispatched): ScimSyncDispatcher
    {
        $bus = self::createStub(MessageBusInterface::class);
        $bus->method('dispatch')
            ->willReturnCallback(static function (object $message, array $context = []) use (&$dispatched): Envelope {
                $dispatched[] = $message;

                return new Envelope($message);
            });

        $container = self::getContainer();

        return new ScimSyncDispatcher(
            $bus,
            $container->get(ScimGroupResolver::class),
            $container->get(ScimMemberGroups::class),
            $container->get(BodyRepository::class),
            $container->get(BodyMemberRepository::class),
            $container->get(GroupRepository::class),
        );
    }

    /**
     * @param list<object> $dispatched
     *
     * @return list<string>
     */
    private function sourceKeys(array $dispatched): array
    {
        return array_values(array_map(
            static fn (object $message): string => $message instanceof SyncGroupMessage
                ? $message->getSourceKey()
                : '',
            $dispatched,
        ));
    }

    /**
     * The projection's form of the installation's foundation key: the same composite the
     * dispatcher renders, which is the body group's source key.
     */
    private function foundationKey(RegisterInstallation $installation): string
    {
        return sprintf(
            '%s-%d.%d.%d.%d',
            $installation->foundation->getMeetingType()->value,
            $installation->foundation->getMeetingNumber(),
            $installation->foundation->getDecisionPoint(),
            $installation->foundation->getDecisionNumber(),
            $installation->foundation->sequence,
        );
    }
}
