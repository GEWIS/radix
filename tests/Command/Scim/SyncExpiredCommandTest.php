<?php

declare(strict_types=1);

namespace App\Tests\Command\Scim;

use App\Command\Scim\SyncExpiredCommand;
use App\Entity\Association\Member;
use App\Message\Scim\SyncUserMessage;
use App\Repository\Association\BodyMemberRepository;
use App\Repository\Association\BodyRepository;
use App\Repository\Association\MemberRepository;
use App\Repository\User\GroupRepository;
use App\Service\Scim\ScimGroupResolver;
use App\Service\Scim\ScimMemberGroups;
use App\Service\Scim\ScimSyncDispatcher;
use App\Tests\Integration\DatabaseTestCase;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

use function array_filter;
use function array_values;

#[CoversClass(SyncExpiredCommand::class)]
final class SyncExpiredCommandTest extends DatabaseTestCase
{
    /** @var list<object> */
    private array $dispatched = [];

    private MemberRepository $memberRepository;
    private SyncExpiredCommand $command;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dispatched = [];
        $container = self::getContainer();
        $this->memberRepository = $container->get(MemberRepository::class);

        $bus = self::createStub(MessageBusInterface::class);
        $bus->method('dispatch')
            ->willReturnCallback(function (object $message, array $context = []): Envelope {
                $this->dispatched[] = $message;

                return new Envelope($message);
            });

        $this->command = new SyncExpiredCommand(
            $this->memberRepository,
            new ScimSyncDispatcher(
                $bus,
                $container->get(ScimGroupResolver::class),
                $container->get(ScimMemberGroups::class),
                $container->get(BodyRepository::class),
                $container->get(BodyMemberRepository::class),
                $container->get(GroupRepository::class),
            ),
        );
        $this->command->setRunLockFactory(new LockFactory(new InMemoryStore()));
    }

    public function testItCatchesUpOnMissedExpiriesWhileSkippingDeletedAndSyncedMembers(): void
    {
        $due = $this->member(8000);
        // Several days past expiration with the last push before it: the run missed during
        // downtime must still queue this member.
        $due->expiration = new DateTimeImmutable('-5 days');
        $due->scimId = 'user-remote-8000';
        $due->scimSyncedAt = new DateTimeImmutable('-6 days');

        $deleted = $this->member(8001);
        $deleted->expiration = new DateTimeImmutable('-1 day');
        $deleted->scimId = 'user-remote-8001';
        $deleted->scimSyncedAt = new DateTimeImmutable('-2 days');
        $deleted->deleted = true;

        $synced = $this->member(8002);
        $synced->expiration = new DateTimeImmutable('-1 day');
        $synced->scimId = 'user-remote-8002';
        $synced->scimSyncedAt = new DateTimeImmutable();

        $this->entityManager->flush();

        $tester = new CommandTester($this->command);
        $tester->execute([]);

        $messages = array_values(array_filter(
            $this->dispatched,
            static fn (object $message): bool => $message instanceof SyncUserMessage,
        ));
        self::assertCount(
            1,
            $messages,
        );
        self::assertSame(
            8000,
            $messages[0]->getLidnr(),
        );
        self::assertNotNull($messages[0]->getResyncGroupKeys());
        self::assertContains(
            'current',
            $messages[0]->getResyncGroupKeys(),
        );
        self::assertStringContainsString(
            'Queued 1 expired member sync.',
            $tester->getDisplay(),
        );
    }

    public function testItQueuesNothingWhenNoExpiryIsPending(): void
    {
        $tester = new CommandTester($this->command);
        $tester->execute([]);

        self::assertSame(
            [],
            $this->dispatched,
        );
        self::assertStringContainsString(
            'Queued 0 expired member syncs.',
            $tester->getDisplay(),
        );
    }

    private function member(int $lidnr): Member
    {
        $member = $this->memberRepository->find($lidnr);
        self::assertNotNull($member);

        return $member;
    }
}
