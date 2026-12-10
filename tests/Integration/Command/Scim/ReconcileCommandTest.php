<?php

declare(strict_types=1);

namespace App\Tests\Integration\Command\Scim;

use App\Command\Scim\ReconcileCommand;
use App\Entity\Association\Body;
use App\Entity\Association\Member;
use App\Exception\Scim\ScimException;
use App\Message\Scim\SyncGroupMessage;
use App\Message\Scim\SyncUserMessage;
use App\Repository\Association\BodyRepository;
use App\Repository\Association\MemberRepository;
use App\Repository\User\GroupRepository;
use App\Service\Scim\ScimGroup;
use App\Service\Scim\ScimGroupResolver;
use App\Service\Scim\ScimOperation;
use App\Service\Scim\ScimUser;
use App\Tests\Integration\DatabaseTestCase;
use App\Tests\MessageHandler\Scim\FakeScimClient;
use App\Tests\Support\BuildsScimAdministration;
use PHPUnit\Framework\Attributes\CoversClass;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

use function count;

/**
 * `app:scim:reconcile` pushes every user and group unconditionally, deactivates the accounts of
 * members the register no longer holds from the source's own listing, and reports the orphans it
 * never deletes.
 *
 * The source is the fake client, so every remote state in these tests is exactly the one the test
 * puts in its lists; the bus is a stub that records what the command dispatched.
 */
#[CoversClass(ReconcileCommand::class)]
final class ReconcileCommandTest extends DatabaseTestCase
{
    use BuildsScimAdministration;

    private FakeScimClient $client;
    private LoggerInterface $logger;
    private MessageBusInterface $bus;
    private ReconcileCommand $command;
    private ScimGroupResolver $groupResolver;
    private LockFactory $lockFactory;

    /** @var list<object> */
    private array $dispatched = [];

    private string $display = '';

    protected function setUp(): void
    {
        parent::setUp();

        $this->client = new FakeScimClient();
        $this->logger = self::createStub(LoggerInterface::class);
        $this->dispatched = [];
        $this->display = '';
        $this->groupResolver = self::getContainer()->get(ScimGroupResolver::class);
        // An in-memory store, as the other locked commands' tests use: the container's factory
        // locks a file the other container this lock exists to exclude would also have to see.
        $this->lockFactory = new LockFactory(new InMemoryStore());

        $this->bus = self::createStub(MessageBusInterface::class);
        $this->bus->method('dispatch')
            ->willReturnCallback(function (object $message, array $context = []): Envelope {
                $this->dispatched[] = $message;

                return new Envelope($message);
            });

        $this->command = $this->makeCommand();
    }

    public function testItDispatchesEveryMemberAndGroup(): void
    {
        $this->invoke();

        $expected = [];
        foreach ($this->localMembers() as $member) {
            $expected[] = [
                'user',
                (int) $member->lidnr,
            ];
        }

        foreach ($this->groupResolver->allSourceKeys() as $sourceKey) {
            $expected[] = [
                'group',
                $sourceKey,
            ];
        }

        self::assertSame(
            $expected,
            $this->sequence(),
        );
        self::assertStringContainsString(
            'Dispatched ' . count($this->localMembers()) . ' users',
            $this->display,
        );
    }

    public function testItDispatchesTheCustomGroupsToo(): void
    {
        $body = self::getContainer()->get(BodyRepository::class)->findAll()[0];
        self::assertInstanceOf(
            Body::class,
            $body,
        );
        $group = $this->aCustomGroup($body);

        $this->invoke();

        $dispatchedGroupKeys = [];
        foreach ($this->dispatched as $message) {
            if (!($message instanceof SyncGroupMessage)) {
                continue;
            }

            $dispatchedGroupKeys[] = $message->getSourceKey();
        }

        self::assertContains(
            (string) $group->sourceKey,
            $dispatchedGroupKeys,
        );
    }

    public function testItDeactivatesTheAccountsOfGoneMembers(): void
    {
        $this->client->listedUsers = [
            new ScimUser(
                userName: 'm99999',
                remoteId: 'gone-1',
                active: true,
            ),
            // A member the register holds: the push covers it, the deactivation does not.
            new ScimUser(
                userName: 'm8000',
                remoteId: 'held-1',
                active: true,
            ),
        ];

        $this->invoke();

        self::assertEquals(
            [
                [
                    'gone-1',
                    [
                        ScimOperation::replace(
                            'active',
                            false,
                        ),
                    ],
                ],
            ],
            $this->client->userPatches,
        );
        self::assertStringContainsString(
            'Deactivated 1 account',
            $this->display,
        );
    }

    public function testItReportsTheAlreadyInactiveAccountsAsOrphans(): void
    {
        $this->client->listedUsers = [
            new ScimUser(
                userName: 'm99998',
                remoteId: 'inactive-1',
                active: false,
            ),
            // Not the sync's scheme: the source's own account, never touched.
            new ScimUser(
                userName: 'akadmin',
                remoteId: 'native-1',
            ),
        ];

        $this->invoke();

        self::assertSame(
            [],
            $this->client->userPatches,
        );
        self::assertStringContainsString(
            '1: m99998',
            $this->display,
        );
        self::assertStringNotContainsString(
            'akadmin',
            $this->display,
        );
    }

    public function testItReportsTheGroupsNoLocalGroupProduces(): void
    {
        $this->client->listedGroups = [
            new ScimGroup(
                displayName: 'Leftover body',
                externalId: 'BODY:BV-99999.99999.99999.99999',
                remoteId: 'group-remote-leftover',
            ),
            // The sync produces this group, so the dispatched group sync adopts it.
            new ScimGroup(
                displayName: 'BOARD_Current',
                externalId: 'BOARD:current',
                remoteId: 'group-remote-current',
            ),
        ];

        $this->invoke();

        self::assertStringContainsString(
            'BODY:BV-99999.99999.99999.99999',
            $this->display,
        );
        self::assertStringNotContainsString(
            'BOARD:current',
            $this->display,
        );
    }

    public function testItReportsTheCustomGroupWhoseRowIsGone(): void
    {
        $this->client->listedGroups = [
            new ScimGroup(
                displayName: 'Deleted custom group',
                externalId: 'GROUP:99999',
                remoteId: 'group-remote-gone',
            ),
        ];

        $this->invoke();

        self::assertStringContainsString(
            'GROUP:99999',
            $this->display,
        );
    }

    public function testADryRunDispatchesAndPatchesNothing(): void
    {
        $this->client->listedUsers = [
            new ScimUser(
                userName: 'm99999',
                remoteId: 'gone-1',
                active: true,
            ),
        ];

        $this->invoke([
            '--dry-run' => true,
        ]);

        self::assertSame(
            [],
            $this->dispatched,
        );
        self::assertSame(
            [],
            $this->client->userPatches,
        );
        self::assertStringContainsString(
            'would dispatch',
            $this->display,
        );
        self::assertStringContainsString(
            'would deactivate',
            $this->display,
        );
    }

    public function testTheTypeOptionLimitsTheRun(): void
    {
        $this->invoke([
            '--type' => [
                'user',
            ],
        ]);

        foreach ($this->dispatched as $message) {
            self::assertInstanceOf(
                SyncUserMessage::class,
                $message,
            );
        }

        $this->dispatched = [];
        $this->invoke([
            '--type' => [
                'group',
            ],
        ]);

        foreach ($this->dispatched as $message) {
            self::assertInstanceOf(
                SyncGroupMessage::class,
                $message,
            );
        }
    }

    public function testAnUnknownTypeIsRefused(): void
    {
        $tester = new CommandTester($this->command);
        $tester->execute([
            '--type' => [
                'user',
                'banana',
            ],
        ]);

        self::assertSame(
            Command::INVALID,
            $tester->getStatusCode(),
        );
        self::assertStringContainsString(
            '--type may only be "user" and "group"',
            $tester->getDisplay(),
        );
    }

    public function testADisabledScimRefusesToRun(): void
    {
        $this->command = $this->makeCommand(
            scimEnabled: false,
        );

        $this->invoke();

        self::assertSame(
            [],
            $this->dispatched,
        );
        self::assertStringContainsString(
            'SCIM is disabled',
            $this->display,
        );
        self::assertSame(
            [],
            $this->client->calls,
        );
    }

    /**
     * A run that finds the lock taken reports success without doing anything: every run recomputes
     * what the previous run would have done, so the running one also covers this due time.
     */
    public function testItStandsDownWhileAnotherRunIsStillInFlight(): void
    {
        $inFlight = $this->lockFactory->createLock('app:scim:reconcile');
        self::assertTrue(
            $inFlight->acquire(),
        );

        $this->invoke();

        self::assertSame(
            [],
            $this->dispatched,
        );
        self::assertSame(
            [],
            $this->client->calls,
        );
        self::assertStringContainsString(
            'still in flight, standing down',
            $this->display,
        );
    }

    /**
     * One unreachable account does not stop the run: the next nightly run retries, because the
     * listing check is the idempotent marker. The failure is logged and the run continues with
     * the accounts behind it.
     */
    public function testADeactivationFailureDoesNotStopTheRun(): void
    {
        $this->client->listedUsers = [
            new ScimUser(
                userName: 'm99999',
                remoteId: 'gone-1',
                active: true,
            ),
            new ScimUser(
                userName: 'm99998',
                remoteId: 'gone-2',
                active: true,
            ),
        ];
        $this->client->patchUserFailure = new ScimException(
            'PATCH /Users/gone-1',
            500,
            true,
            'The source is down',
        );

        $logger = self::createMock(LoggerInterface::class);
        $logger->expects(
            self::exactly(2),
        )->method(
            'warning',
        );
        $this->command = $this->makeCommand(
            logger: $logger,
        );

        $this->invoke();

        self::assertSame(
            [
                'gone-1',
                'gone-2',
            ],
            $this->client->userPatchAttempts,
        );
        self::assertSame(
            [],
            $this->client->userPatches,
        );
        self::assertStringNotContainsString(
            'Deactivated',
            $this->display,
        );
    }

    /**
     * A console line must not carry an escape sequence a remote object supplied.
     */
    public function testTheOrphanReportStripsNonPrintableCharacters(): void
    {
        $this->client->listedGroups = [
            new ScimGroup(
                displayName: 'Escaped orphan',
                externalId: "GROUP:evil\x07\x1b[31m",
                remoteId: 'group-remote-evil',
            ),
        ];

        $this->invoke();

        self::assertStringContainsString(
            'GROUP:evil??[31m',
            $this->display,
        );
        self::assertStringNotContainsString(
            "\x07",
            $this->display,
        );
        self::assertStringNotContainsString(
            "\x1b",
            $this->display,
        );
    }

    /**
     * The dry run reports the group orphans as the real run does: the orphan listing is a read,
     * and what the run would leave alone is part of what it reports.
     */
    public function testADryRunStillReportsTheGroupOrphans(): void
    {
        $this->client->listedGroups = [
            new ScimGroup(
                displayName: 'Deleted custom group',
                externalId: 'GROUP:99999',
                remoteId: 'group-remote-gone',
            ),
        ];

        $this->invoke([
            '--dry-run' => true,
        ]);

        self::assertSame(
            [],
            $this->dispatched,
        );
        self::assertStringContainsString(
            'would dispatch',
            $this->display,
        );
        self::assertStringContainsString(
            'GROUP:99999',
            $this->display,
        );
    }

    /**
     * @param array<string, mixed> $input
     */
    private function invoke(array $input = []): void
    {
        $tester = new CommandTester($this->command);
        $tester->execute($input);
        $this->display = $tester->getDisplay();
        self::assertSame(
            0,
            $tester->getStatusCode(),
            $this->display,
        );
    }

    private function makeCommand(
        bool $scimEnabled = true,
        ?LoggerInterface $logger = null,
    ): ReconcileCommand {
        $container = self::getContainer();
        $command = new ReconcileCommand(
            $this->client,
            $container->get(MemberRepository::class),
            $container->get(GroupRepository::class),
            $this->groupResolver,
            $this->bus,
            $logger ?? $this->logger,
            $scimEnabled,
        );
        $command->setRunLockFactory(
            $this->lockFactory,
        );

        return $command;
    }

    /**
     * The dispatched messages as kind and identifier pairs, in order.
     *
     * @return list<array{0: string, 1: int|string}>
     */
    private function sequence(): array
    {
        $sequence = [];
        foreach ($this->dispatched as $message) {
            if ($message instanceof SyncUserMessage) {
                $sequence[] = [
                    'user',
                    $message->getLidnr(),
                ];
            } elseif ($message instanceof SyncGroupMessage) {
                $sequence[] = [
                    'group',
                    $message->getSourceKey(),
                ];
            }
        }

        return $sequence;
    }

    /**
     * @return list<Member>
     */
    private function localMembers(): array
    {
        return self::getContainer()->get(MemberRepository::class)->findAll();
    }
}
