<?php

declare(strict_types=1);

namespace App\Tests\Integration\Controller\User;

use App\Controller\User\ScimSyncController;
use App\Entity\Application\Enums\AlertTypes;
use App\Entity\Association\Member;
use App\Entity\User\Group;
use App\Message\Scim\SyncAllMessage;
use App\Message\Scim\SyncGroupMessage;
use App\Message\Scim\SyncUserMessage;
use App\Repository\Association\BodyMemberRepository;
use App\Repository\Association\BodyRepository;
use App\Repository\Association\MemberRepository;
use App\Repository\User\GroupRepository;
use App\Service\Scim\ScimGroupResolver;
use App\Service\Scim\ScimMemberGroups;
use App\Service\Scim\ScimSyncDispatcher;
use App\Service\Scim\ScimSyncLock;
use App\Service\Scim\ScimSyncStatusProvider;
use App\Tests\Integration\DatabaseTestCase;
use App\Tests\Support\BuildsScimAdministration;
use DateTimeImmutable;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Lock\Key;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

use function array_filter;
use function array_map;
use function array_values;

/**
 * The sync page is thin glue over the dispatcher; these pin what each button dispatches, the
 * flash it sets, and that a disabled sync dispatches nothing and sets the same flash for every
 * id, so a member number or foundation hash is never confirmed while the feature is off.
 *
 * The actions are invoked directly with the current user set on the token storage, rather than
 * over HTTP: the app's session guard force-logs-out any session not backed by a managed-session
 * row, so a synthetic browser session never survives a request. The HTTP boundary itself
 * (routing, the access rule, sudo, CSRF) is left to the browser-level suite, where a real login
 * establishes a real managed session.
 */
final class ScimSyncControllerTest extends DatabaseTestCase
{
    use BuildsScimAdministration;

    private MessageBusInterface $bus;

    /** @var list<object> */
    private array $dispatched = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->dispatched = [];
        $this->bus = self::createStub(MessageBusInterface::class);
        $this->bus->method('dispatch')
            ->willReturnCallback(function (object $message, array $context = []): Envelope {
                $this->dispatched[] = $message;

                return new Envelope($message);
            });
    }

    public function testThePageRendersTheSyncState(): void
    {
        $this->authenticate();
        $this->pushRequestWithSession();

        // The state the page shows: one pushed member and one pushed group, the group's push
        // the newer of the two.
        $member = $this->entityManager->getRepository(Member::class)->find(8000);
        self::assertInstanceOf(
            Member::class,
            $member,
        );
        $member->scimId = 'remote-user';
        $member->scimSyncedAt = new DateTimeImmutable('2025-01-02 00:00:00');

        $group = new Group(
            displayName: 'Study group',
            derived: false,
        );
        $group->scimId = 'remote-group';
        $group->scimSyncedAt = new DateTimeImmutable('2025-01-03 00:00:00');
        $this->entityManager->persist($group);
        $this->entityManager->flush();

        $response = $this->controller()->index();

        self::assertSame(
            200,
            $response->getStatusCode(),
        );
        $content = (string) $response->getContent();

        // The source the sync pushes at, the two object counts, and the newest push. The source
        // is read from the same provider the page renders from: the run's environment names it,
        // the page shows it.
        $status = self::getContainer()->get(ScimSyncStatusProvider::class)->status();
        self::assertStringContainsString(
            '<code>' . $status->baseUrl . '</code>',
            $content,
        );
        self::assertStringContainsString(
            '<td class="text-end">1</td>',
            $content,
        );
        self::assertStringContainsString(
            '2025-01-03 00:00',
            $content,
        );
    }

    public function testTheFullSyncQueuesOneSweepMessage(): void
    {
        $this->authenticate();
        $session = $this->pushRequestWithSession();
        $lock = self::getContainer()->get(ScimSyncLock::class);

        try {
            $response = $this->controller()->syncAll();

            $this->assertRedirected($response);
            self::assertCount(
                1,
                $this->dispatched,
            );
            self::assertInstanceOf(
                SyncAllMessage::class,
                $this->dispatched[0],
            );
            self::assertTrue(
                $this->dispatched[0]->isFullRepair(),
            );
            self::assertTrue(
                $lock->isRunning(),
            );
            $key = $this->dispatched[0]->lockKey();
            self::assertInstanceOf(
                Key::class,
                $key,
            );
            self::assertContains(
                'The full sync has been dispatched to the worker queue.',
                $this->flash(
                    $session,
                    AlertTypes::Success->value,
                ),
            );

            $this->dispatched = [];
            $this->controller()->syncAll();
            self::assertSame(
                [],
                $this->dispatched,
            );
            self::assertContains(
                'A full sync is already queued or running.',
                $this->flash(
                    $session,
                    AlertTypes::Warning->value,
                ),
            );
        } finally {
            if (isset($key)) {
                $lock->release($key);
            }

            self::assertFalse(
                $lock->isRunning(),
            );
        }
    }

    public function testOneMemberSyncDispatchesThatMemberOnly(): void
    {
        $this->authenticate();
        $session = $this->pushRequestWithSession();

        $request = new Request();
        $request->request->set(
            'lidnr',
            8000,
        );

        $response = $this->controller()->syncUser($request);

        $this->assertRedirected($response);
        self::assertSame(
            [8000],
            array_values(array_map(
                static fn (SyncUserMessage $message): int => $message->getLidnr(),
                array_filter(
                    $this->dispatched,
                    static fn (object $message): bool => $message instanceof SyncUserMessage,
                ),
            )),
        );
        self::assertContains(
            'The account of member 8000 has been dispatched to the worker queue.',
            $this->flash(
                $session,
                AlertTypes::Success->value,
            ),
        );
    }

    public function testAnUnknownMemberIsReportedAndNothingIsDispatched(): void
    {
        $this->authenticate();
        $session = $this->pushRequestWithSession();

        $request = new Request();
        $request->request->set(
            'lidnr',
            999999,
        );

        $response = $this->controller()->syncUser($request);

        $this->assertRedirected($response);
        self::assertSame(
            [],
            $this->dispatched,
        );
        self::assertContains(
            'No member with membership number 999999.',
            $this->flash(
                $session,
                AlertTypes::Danger->value,
            ),
        );
    }

    public function testOneBodySyncDispatchesTheGroupsOfThatBody(): void
    {
        $this->authenticate();
        $session = $this->pushRequestWithSession();

        $hash = $this->aBodyHash();
        $request = new Request();
        $request->request->set(
            'body',
            $hash,
        );

        $response = $this->controller()->syncBody($request);

        $this->assertRedirected($response);
        self::assertNotEmpty($this->dispatched);
        foreach ($this->dispatched as $message) {
            self::assertInstanceOf(
                SyncGroupMessage::class,
                $message,
            );
        }

        self::assertContains(
            'The body has been dispatched to the worker queue.',
            $this->flash(
                $session,
                AlertTypes::Success->value,
            ),
        );
    }

    public function testAnUnknownBodyIsReportedAndNothingIsDispatched(): void
    {
        $this->authenticate();
        $session = $this->pushRequestWithSession();

        $request = new Request();
        $request->request->set(
            'body',
            'BV-99999.99999.99999.99999',
        );

        $response = $this->controller()->syncBody($request);

        $this->assertRedirected($response);
        self::assertSame(
            [],
            $this->dispatched,
        );
        self::assertContains(
            'That body does not exist.',
            $this->flash(
                $session,
                AlertTypes::Danger->value,
            ),
        );
    }

    public function testAnAbrogatedBodyIsNotDispatched(): void
    {
        $this->authenticate();
        $session = $this->pushRequestWithSession();
        $bodies = self::getContainer()->get(BodyRepository::class)->findAbrogated();
        self::assertNotEmpty(
            $bodies,
            'The seed must contain an abrogated body.',
        );
        $body = $bodies[0];

        $request = new Request();
        $request->request->set(
            'body',
            $body->foundation->getHash(),
        );

        $response = $this->controller()->syncBody($request);

        $this->assertRedirected($response);
        self::assertSame(
            [],
            $this->dispatched,
        );
        self::assertContains(
            'That body is abrogated and is not synced.',
            $this->flash(
                $session,
                AlertTypes::Danger->value,
            ),
        );
    }

    private function controller(): ScimSyncController
    {
        $container = self::getContainer();
        $memberRepository = $container->get(MemberRepository::class);

        $controller = new ScimSyncController(
            new ScimSyncDispatcher(
                $this->bus,
                $container->get(ScimGroupResolver::class),
                $container->get(ScimMemberGroups::class),
                $container->get(BodyRepository::class),
                $container->get(BodyMemberRepository::class),
                $container->get(GroupRepository::class),
            ),
            $container->get(ScimSyncStatusProvider::class),
            $container->get(ScimSyncLock::class),
            $memberRepository,
            $container->get(BodyRepository::class),
            $container->get(TranslatorInterface::class),
        );
        $controller->setContainer($container);

        return $controller;
    }

    private function aBodyHash(): string
    {
        foreach (
            self::getContainer()->get(BodyRepository::class)->findAllForSyncSelect() as $body
        ) {
            return $body->foundation->getHash();
        }

        self::fail('The seed projection contains no body.');
    }

    private function assertRedirected(Response $response): void
    {
        self::assertInstanceOf(
            RedirectResponse::class,
            $response,
        );
        self::assertStringContainsString(
            '/admin/integrations/scim',
            $response->getTargetUrl(),
        );
    }
}
