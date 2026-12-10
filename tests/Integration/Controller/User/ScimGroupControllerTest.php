<?php

declare(strict_types=1);

namespace App\Tests\Integration\Controller\User;

use App\Controller\User\ScimGroupController;
use App\DataFixtures\Member\MemberPopulationFixture;
use App\Entity\Application\Enums\AlertTypes;
use App\Entity\Association\Body;
use App\Entity\Association\Member;
use App\Message\Scim\SyncGroupMessage;
use App\Repository\Association\BodyRepository;
use App\Repository\Association\MemberRepository;
use App\Repository\User\GroupRepository;
use App\Service\Scim\ScimGroupResolver;
use App\Tests\Integration\DatabaseTestCase;
use App\Tests\Support\BuildsScimAdministration;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

use function sprintf;

/**
 * The body's groups page and the custom groups on it: the derived groups listed read-only, the
 * custom groups created, renamed, given members and deleted, and the sync dispatched for every change.
 *
 * The actions are invoked directly with the current user set on the token storage, as the sync
 * page's test does: the HTTP boundary itself is left to the browser-level suite.
 */
final class ScimGroupControllerTest extends DatabaseTestCase
{
    use BuildsScimAdministration;

    /** @var list<object> */
    private array $dispatched = [];

    private MessageBusInterface $bus;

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

    public function testTheIndexListsTheBodies(): void
    {
        $this->authenticate(8000);
        $this->pushRequestWithSession();

        $response = $this->controller()->index();

        self::assertSame(
            200,
            $response->getStatusCode(),
        );
        self::assertStringContainsString(
            'Bodies',
            (string) $response->getContent(),
        );
    }

    public function testTheBodyPageListsTheDerivedGroupsAndTheCustomGroups(): void
    {
        $this->authenticate(8000);
        $this->pushRequestWithSession();
        $body = $this->anBody();

        $response = $this->controller()->body(
            $this->aRequest(),
            $body,
        );

        self::assertSame(
            200,
            $response->getStatusCode(),
        );
        self::assertStringContainsString(
            'Derived groups',
            (string) $response->getContent(),
        );
        self::assertStringContainsString(
            'Custom groups',
            (string) $response->getContent(),
        );
    }

    /**
     * The member count column reads the group's stored member memberships, and a group without
     * any reads as zero.
     */
    public function testTheBodyPageCountsTheMembersOfTheCustomGroups(): void
    {
        $keyholder = $this->aKeyholder();
        $this->authenticate($keyholder->member->lidnr);

        $counted = $this->aCustomGroup(
            $keyholder->body,
            'Counted group',
        );
        $members = $this->entityManager
            ->getRepository(Member::class)
            ->findBy(
                [],
                [
                    'lidnr' => 'ASC',
                ],
                2,
            );
        self::assertCount(
            2,
            $members,
        );
        foreach ($members as $member) {
            $counted->addMember($member);
        }

        $this->entityManager->flush();

        $this->aCustomGroup(
            $keyholder->body,
            'Empty group',
        );

        $this->pushRequestWithSession();

        $response = $this->controller()->body(
            $this->aRequest(),
            $keyholder->body,
        );

        self::assertSame(
            200,
            $response->getStatusCode(),
        );
        $content = (string) $response->getContent();
        self::assertMatchesRegularExpression(
            '/<td>Counted group<\/td>\s*<td class="text-end">2<\/td>/',
            $content,
        );
        self::assertMatchesRegularExpression(
            '/<td>Empty group<\/td>\s*<td class="text-end">0<\/td>/',
            $content,
        );
    }

    /**
     * A submission that does not validate sets the danger flash and creates nothing: the page
     * re-renders with the form's errors, and no group row or sync message exists.
     */
    public function testAnInvalidSubmissionSetsTheDangerFlashAndCreatesNothing(): void
    {
        $keyholder = $this->aKeyholder();
        $this->authenticate($keyholder->member->lidnr);

        $request = $this->postFormRequest(
            '/admin/scim-sync/bodies/' . $keyholder->body->id . '/groups',
            'scim_custom_group',
            [
                // Blank: the NotBlank constraint refuses it before the name checks.
                'displayName' => '',
            ],
        );
        $this->grantSudo();

        $response = $this->controller()->body(
            $request,
            $keyholder->body,
        );

        // The rejected submission re-renders the page: a rendered submission of this app carries
        // the 422 every re-rendered form carries, and the page holds the danger flash the
        // template consumed while rendering it.
        self::assertSame(
            422,
            $response->getStatusCode(),
        );
        self::assertStringContainsString(
            'The group could not be created.',
            (string) $response->getContent(),
        );
        self::assertSame(
            [],
            self::getContainer()->get(GroupRepository::class)->findCustomByBody(
                $keyholder->body,
            ),
        );
        self::assertSame(
            [],
            $this->dispatched,
        );
    }

    public function testAKeyholderCreatesACustomGroupAndTheSyncIsDispatched(): void
    {
        $keyholder = $this->aKeyholder();
        $this->authenticate($keyholder->member->lidnr);

        $request = $this->postFormRequest(
            '/admin/scim-sync/bodies/' . $keyholder->body->id . '/groups',
            'scim_custom_group',
            [
                'displayName' => 'Study group',
            ],
        );
        $this->grantSudo();
        $session = $request->getSession();

        $response = $this->controller()->body(
            $request,
            $keyholder->body,
        );

        $this->assertRedirected($response);

        $groups = self::getContainer()->get(GroupRepository::class)->findCustomByBody(
            $keyholder->body,
        );
        self::assertCount(
            1,
            $groups,
        );
        $group = $groups[0];
        self::assertSame(
            'BODY_' . $keyholder->body->abbr . '_STUDY GROUP',
            $group->displayName,
        );
        self::assertFalse($group->derived);
        self::assertSame(
            'GROUP:' . $group->id,
            $group->sourceKey,
        );

        self::assertEquals(
            [
                new SyncGroupMessage(
                    'GROUP:' . $group->id,
                ),
            ],
            $this->dispatched,
        );
        self::assertContains(
            'The group has been created.',
            $this->flash(
                $session,
                AlertTypes::Success->value,
            ),
        );
    }

    public function testAnAbrogatedBodyTakesNoNewCustomGroups(): void
    {
        $bodies = self::getContainer()->get(BodyRepository::class)->findAbrogated();
        self::assertNotEmpty(
            $bodies,
            'The seed must have an abrogated body.',
        );
        $body = $bodies[0];

        // An administrator passes the voter; no form is built for an abrogated body, so
        // nothing is created.
        $this->authenticate(8000);
        $this->pushRequestWithSession();

        $request = $this->postFormRequest(
            '/admin/scim-sync/bodies/' . $body->id . '/groups',
            'scim_custom_group',
            [
                'displayName' => 'Study group',
            ],
        );
        $this->grantSudo();

        $response = $this->controller()->body(
            $request,
            $body,
        );

        self::assertSame(
            200,
            $response->getStatusCode(),
        );
        self::assertSame(
            [],
            self::getContainer()->get(GroupRepository::class)->findCustomByBody(
                $body,
            ),
        );
        self::assertSame(
            [],
            $this->dispatched,
        );
    }

    public function testAKeyholderRenamesACustomGroupAndTheSyncIsDispatched(): void
    {
        $keyholder = $this->aKeyholder();
        $group = $this->aCustomGroup($keyholder->body);
        $this->authenticate($keyholder->member->lidnr);

        $request = $this->postFormRequest(
            '/admin/scim-sync/groups/' . $group->id . '/edit',
            'scim_custom_group',
            [
                'displayName' => 'Renamed group',
            ],
        );
        $this->grantSudo();

        $response = $this->controller()->edit(
            $request,
            $group,
        );

        $this->assertRedirected($response);
        self::assertSame(
            'Renamed group',
            self::getContainer()->get(GroupRepository::class)->find($group->id)?->displayName,
        );
        self::assertEquals(
            [
                new SyncGroupMessage(
                    (string) $group->sourceKey,
                ),
            ],
            $this->dispatched,
        );
    }

    public function testTheEditPageRendersTheRenameAndMemberAddFormCsrfTokens(): void
    {
        $keyholder = $this->aKeyholder();
        $group = $this->aCustomGroup($keyholder->body);
        $this->authenticate($keyholder->member->lidnr);

        $session = self::getContainer()->get('session.factory')->createSession();
        $request = Request::create(
            '/admin/scim-sync/groups/' . $group->id . '/edit',
        );
        $request->setSession($session);
        self::getContainer()->get('request_stack')->push($request);
        $this->grantSudo();

        $response = $this->controller()->edit(
            $request,
            $group,
        );

        self::assertSame(
            200,
            $response->getStatusCode(),
        );
        $content = (string) $response->getContent();
        self::assertStringContainsString(
            'scim_custom_group[_csrf_token]',
            $content,
        );
        self::assertStringContainsString(
            'member_lookup[_csrf_token]',
            $content,
        );
    }

    public function testAMemberIsAddedToAndRemovedFromACustomGroup(): void
    {
        $keyholder = $this->aKeyholder();
        $group = $this->aCustomGroup($keyholder->body);
        $this->authenticate($keyholder->member->lidnr);

        $member = self::getContainer()->get(MemberRepository::class)->find(
            MemberPopulationFixture::ORDINARY,
        );
        self::assertNotNull($member);

        $addRequest = $this->postFormRequest(
            '/admin/scim-sync/groups/' . $group->id . '/members',
            'member_lookup',
            [
                'name' => $member->getFullName(),
                'lidnr' => (string) $member->lidnr,
            ],
        );
        $this->grantSudo();

        $this->controller()->addMember(
            $addRequest,
            $group,
        );

        self::assertTrue($group->isMember($member->lidnr));
        self::assertCount(
            1,
            $this->dispatched,
        );

        // The membership is stored, so a fresh read of the group holds the member.
        $this->entityManager->clear();
        $stored = self::getContainer()->get(GroupRepository::class)->find($group->id);
        self::assertNotNull($stored);
        self::assertTrue($stored->isMember($member->lidnr));

        $this->dispatched = [];
        $this->controller()->removeMember(
            $stored,
            $member->lidnr,
        );

        // The removal is stored too: without it the member would be back on the next read.
        $this->entityManager->clear();
        $again = self::getContainer()->get(GroupRepository::class)->find($group->id);
        self::assertNotNull($again);
        self::assertFalse($again->isMember($member->lidnr));
        self::assertCount(
            1,
            $this->dispatched,
        );
    }

    public function testDeletingACustomGroupLeavesTheSourceObjectToTheReconciliation(): void
    {
        $keyholder = $this->aKeyholder();
        $group = $this->aCustomGroup($keyholder->body);
        $this->authenticate($keyholder->member->lidnr);
        $this->pushRequestWithSession();
        $this->grantSudo();

        $groupId = $group->id;
        $this->controller()->delete($group);

        self::assertNull(
            self::getContainer()->get(GroupRepository::class)->find($groupId),
        );
        // Nothing is dispatched: a SCIM DELETE removes the underlying Authentik object, and the
        // reconciliation reports the orphan rather than deleting it.
        self::assertSame(
            [],
            $this->dispatched,
        );
    }

    public function testAHiddenMemberCannotBeAddedToACustomGroup(): void
    {
        $keyholder = $this->aKeyholder();
        $group = $this->aCustomGroup($keyholder->body);
        $this->authenticate($keyholder->member->lidnr);

        // The seed hides these members at their own request, and a hidden member is in no group.
        $member = self::getContainer()->get(MemberRepository::class)->find(
            MemberPopulationFixture::HIDDEN,
        );
        self::assertNotNull($member);

        self::assertSame(
            [],
            self::getContainer()->get(MemberRepository::class)->findActiveLidnrs([$member->lidnr]),
        );

        $request = $this->postFormRequest(
            '/admin/scim-sync/groups/' . $group->id . '/members',
            'member_lookup',
            [
                'name' => $member->getFullName(),
                'lidnr' => (string) $member->lidnr,
            ],
        );
        $this->grantSudo();

        $this->controller()->addMember(
            $request,
            $group,
        );

        self::assertFalse($group->isMember($member->lidnr));
        self::assertContains(
            'A hidden, expired or deleted member cannot be added to a group.',
            $this->flash(
                $request->getSession(),
                AlertTypes::Danger->value,
            ),
        );
        self::assertSame(
            [],
            $this->dispatched,
        );
    }

    public function testAGroupCanContainAnotherGroup(): void
    {
        $keyholder = $this->aKeyholder();
        $group = $this->aCustomGroup($keyholder->body);
        $child = $this->aCustomGroup($keyholder->body);
        $this->authenticate($keyholder->member->lidnr);

        $request = $this->postFieldsRequest(
            '/admin/scim-sync/groups/' . $group->id . '/nested',
            [
                'child' => (string) $child->sourceKey,
            ],
        );
        $this->grantSudo();

        $this->controller()->addNestedGroup(
            $request,
            $group,
        );

        self::assertTrue($group->hasNestedGroup($child));
        self::assertEquals(
            [
                new SyncGroupMessage(
                    (string) $group->sourceKey,
                ),
            ],
            $this->dispatched,
        );
    }

    public function testACycleInGroupContainmentIsRefused(): void
    {
        $keyholder = $this->aKeyholder();
        $group = $this->aCustomGroup($keyholder->body);
        $child = $this->aCustomGroup($keyholder->body);
        $group->addNestedGroup($child);
        $this->entityManager->flush();
        $this->authenticate($keyholder->member->lidnr);

        $request = $this->postFieldsRequest(
            '/admin/scim-sync/groups/' . $child->id . '/nested',
            [
                'child' => (string) $group->sourceKey,
            ],
        );
        $this->grantSudo();

        $this->controller()->addNestedGroup(
            $request,
            $child,
        );

        self::assertFalse($child->hasNestedGroup($group));
        self::assertSame(
            [],
            $this->dispatched,
        );
    }

    public function testANestedDerivedGroupGetsItsRowWhenItHasNotBeenPushedYet(): void
    {
        $keyholder = $this->aKeyholder();
        $group = $this->aCustomGroup($keyholder->body);
        $this->authenticate($keyholder->member->lidnr);

        $sourceKeys = self::getContainer()->get(ScimGroupResolver::class)->allSourceKeys();
        self::assertNotEmpty(
            $sourceKeys,
            'The seed must have bodies.',
        );
        $sourceKey = $sourceKeys[0];

        // A derived group gets its row on the first push; the seed holds no rows, so the
        // containment has to create this one.
        self::assertNull(
            self::getContainer()->get(GroupRepository::class)->findOneBy(
                [
                    'sourceKey' => $sourceKey,
                ],
            ),
        );

        $request = $this->postFieldsRequest(
            '/admin/scim-sync/groups/' . $group->id . '/nested',
            [
                'child' => $sourceKey,
            ],
        );
        $this->grantSudo();

        $this->controller()->addNestedGroup(
            $request,
            $group,
        );

        $child = self::getContainer()->get(GroupRepository::class)->findOneBy(
            [
                'sourceKey' => $sourceKey,
            ],
        );
        self::assertNotNull($child);
        self::assertTrue($child->derived);
        self::assertTrue($group->hasNestedGroup($child));
        self::assertEquals(
            [
                new SyncGroupMessage(
                    (string) $group->sourceKey,
                ),
            ],
            $this->dispatched,
        );
    }

    public function testTheEditPagePaginatesTheMembers(): void
    {
        $keyholder = $this->aKeyholder();
        $group = $this->aCustomGroup($keyholder->body);
        $this->authenticate($keyholder->member->lidnr);

        $members = $this->entityManager
            ->getRepository(Member::class)
            ->findBy(
                [],
                [
                    'lidnr' => 'ASC',
                ],
                12,
            );
        self::assertCount(
            12,
            $members,
        );
        foreach ($members as $member) {
            $group->addMember($member);
        }

        $this->entityManager->flush();

        $request = $this->aSessionRequest(
            '/admin/scim-sync/groups/' . $group->id . '/edit',
        );
        $this->grantSudo();

        $first = $this->controller()->edit(
            $request,
            $group,
        );
        $firstContent = (string) $first->getContent();
        self::assertSame(
            200,
            $first->getStatusCode(),
        );
        self::assertStringContainsString(
            '/members/' . $members[9]->lidnr . '/remove',
            $firstContent,
        );
        self::assertStringNotContainsString(
            '/members/' . $members[10]->lidnr . '/remove',
            $firstContent,
        );

        $second = $this->controller()->edit(
            $request,
            $group,
            2,
            10,
        );
        $secondContent = (string) $second->getContent();
        self::assertSame(
            200,
            $second->getStatusCode(),
        );
        self::assertStringContainsString(
            '/members/' . $members[10]->lidnr . '/remove',
            $secondContent,
        );
        self::assertStringNotContainsString(
            '/members/' . $members[9]->lidnr . '/remove',
            $secondContent,
        );
    }

    public function testTheEditPagePaginatesTheContainedGroups(): void
    {
        $keyholder = $this->aKeyholder();
        $group = $this->aCustomGroup($keyholder->body);
        $this->authenticate($keyholder->member->lidnr);

        $children = [];
        for ($i = 1; $i <= 12; $i++) {
            $child = $this->aCustomGroup($keyholder->body);
            $child->displayName = sprintf(
                'Contained %02d',
                $i,
            );
            $children[] = $child;
            $group->addNestedGroup($child);
        }

        $this->entityManager->flush();

        $request = $this->aSessionRequest(
            '/admin/scim-sync/groups/' . $group->id . '/edit',
        );
        $this->grantSudo();

        $first = $this->controller()->edit(
            $request,
            $group,
        );
        $firstContent = (string) $first->getContent();
        self::assertSame(
            200,
            $first->getStatusCode(),
        );
        self::assertStringContainsString(
            '/nested/' . $children[9]->id . '/remove',
            $firstContent,
        );
        self::assertStringNotContainsString(
            '/nested/' . $children[10]->id . '/remove',
            $firstContent,
        );

        $second = $this->controller()->edit(
            $request,
            $group,
            1,
            10,
            2,
            10,
        );
        $secondContent = (string) $second->getContent();
        self::assertSame(
            200,
            $second->getStatusCode(),
        );
        self::assertStringContainsString(
            '/nested/' . $children[10]->id . '/remove',
            $secondContent,
        );
        self::assertStringNotContainsString(
            '/nested/' . $children[9]->id . '/remove',
            $secondContent,
        );
    }

    /**
     * A request with its own session, for the actions that read the request stack.
     */
    private function aSessionRequest(
        string $uri,
    ): Request {
        $request = Request::create($uri);
        $request->setSession(
            self::getContainer()->get('session.factory')->createSession(),
        );
        self::getContainer()->get('request_stack')->push($request);

        return $request;
    }

    private function controller(): ScimGroupController
    {
        $container = self::getContainer();

        $controller = new ScimGroupController(
            $container->get(BodyRepository::class),
            $container->get(GroupRepository::class),
            $container->get(MemberRepository::class),
            $container->get(ScimGroupResolver::class),
            $this->bus,
            $this->entityManager,
            $container->get(TranslatorInterface::class),
        );
        $controller->setContainer($container);

        return $controller;
    }

    private function anBody(): Body
    {
        $body = self::getContainer()->get(BodyRepository::class)->findAll()[0];
        self::assertInstanceOf(
            Body::class,
            $body,
        );

        return $body;
    }

    private function aRequest(): Request
    {
        return new Request();
    }

    private function assertRedirected(Response $response): void
    {
        self::assertInstanceOf(
            RedirectResponse::class,
            $response,
        );
    }
}
