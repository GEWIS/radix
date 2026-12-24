<?php

declare(strict_types=1);

namespace App\Tests\Integration\Controller\User;

use App\Controller\User\ScimGroupController;
use App\DataFixtures\Member\MemberPopulationFixture;
use App\Entity\Application\Enums\AlertTypes;
use App\Entity\Association\Body;
use App\Entity\Association\BodyMember;
use App\Entity\Association\Member;
use App\Entity\Register\Enums\InstallationFunctions;
use App\Entity\User\GroupPermission;
use App\Message\Scim\DeleteGroupMessage;
use App\Message\Scim\SyncGroupMessage;
use App\Repository\Association\BodyMemberRepository;
use App\Repository\Association\BodyRepository;
use App\Repository\Association\MemberRepository;
use App\Repository\User\GroupRepository;
use App\Service\Scim\ScimCustomGroupService;
use App\Service\Scim\ScimGroupCatalog;
use App\Service\Scim\ScimGroupMembership;
use App\Service\Scim\ScimGroupResolver;
use App\Tests\Integration\DatabaseTestCase;
use App\Tests\Support\BuildsScimAdministration;
use DateTimeImmutable;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Contracts\Translation\TranslatorInterface;

use function array_column;
use function in_array;
use function json_decode;
use function stripos;

use const JSON_THROW_ON_ERROR;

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
        $this->grantSudo();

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

    public function testTheBodyPageRefusesAMemberNotInstalledInTheBody(): void
    {
        $chair = $this->aBodyChair();
        $this->authenticate($chair->member->lidnr);
        $this->pushRequestWithSession();
        $this->grantSudo();

        $body = $this->anActiveBodyNotInstalledIn($chair);

        $this->expectException(AccessDeniedException::class);
        $this->controller()->body(
            $this->aRequest(),
            $body,
        );
    }

    public function testAnInstalledOrdinaryMemberSeesTheBodyPageReadOnly(): void
    {
        $ordinary = $this->anOrdinaryInstallation();
        $this->authenticate($ordinary->member->lidnr);
        $this->pushRequestWithSession();
        $this->grantSudo();

        $response = $this->controller()->body(
            $this->aRequest(),
            $ordinary->body,
        );

        self::assertSame(
            200,
            $response->getStatusCode(),
        );
        $content = (string) $response->getContent();
        self::assertStringContainsString(
            'Derived groups',
            $content,
        );
        self::assertStringContainsString(
            'Custom groups',
            $content,
        );
        self::assertStringNotContainsString(
            'data-bs-target="#derived-groups"',
            $content,
        );
        self::assertStringNotContainsString(
            'create-body-group-modal',
            $content,
        );
        self::assertStringNotContainsString(
            'Sync now',
            $content,
        );
        self::assertStringNotContainsString(
            'SCIM id',
            $content,
        );
        self::assertStringContainsString(
            '/admin/bodies/groups',
            $content,
        );
    }

    public function testTheEditFormKeepsTheBodyPrefixFixed(): void
    {
        $chair = $this->aBodyChair();
        $group = $this->aCustomGroup($chair->body);
        $prefix = 'BODY_' . $chair->body->abbr . '_';
        $group->displayName = $prefix . 'STUDY';
        $this->entityManager->flush();
        $this->authenticate($chair->member->lidnr);

        $request = $this->aSessionRequest(
            '/admin/bodies/' . $chair->body->id . '/groups/' . $group->id . '/edit',
        );
        $this->grantSudo();

        $response = $this->controller()->edit(
            $request,
            $group,
            body: $group->body,
        );

        self::assertSame(
            200,
            $response->getStatusCode(),
        );
        $content = (string) $response->getContent();
        self::assertStringContainsString(
            '<span class="input-group-text">' . $prefix . '</span>',
            $content,
        );
        self::assertStringContainsString(
            'value="STUDY"',
            $content,
        );
        self::assertStringNotContainsString(
            'value="' . $prefix . 'STUDY"',
            $content,
        );
    }

    /**
     * The member count column reads the group's stored member memberships, and a group without
     * any reads as zero.
     */
    public function testTheBodyPageCountsTheMembersOfTheCustomGroups(): void
    {
        $chair = $this->aBodyChair();
        $this->authenticate($chair->member->lidnr);

        $counted = $this->aCustomGroup(
            $chair->body,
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
            $chair->body,
            'Empty group',
        );

        $this->pushRequestWithSession();

        $response = $this->controller()->body(
            $this->aRequest(),
            $chair->body,
        );

        self::assertSame(
            200,
            $response->getStatusCode(),
        );
        $content = (string) $response->getContent();
        self::assertMatchesRegularExpression(
            '/<td><code>Counted group<\/code><\/td>\s*<td class="text-end">2<\/td>/',
            $content,
        );
        self::assertMatchesRegularExpression(
            '/<td><code>Empty group<\/code><\/td>\s*<td class="text-end">0<\/td>/',
            $content,
        );
    }

    /**
     * A submission that does not validate sets the danger flash and creates nothing: the page
     * re-renders with the form's errors, and no group row or sync message exists.
     */
    public function testAnInvalidSubmissionSetsTheDangerFlashAndCreatesNothing(): void
    {
        $chair = $this->aBodyChair();
        $this->authenticate($chair->member->lidnr);

        $request = $this->postFormRequest(
            '/admin/bodies/' . $chair->body->id . '/groups',
            'scim_custom_group',
            [
                // Blank: the NotBlank constraint refuses it before the name checks.
                'displayName' => '',
            ],
        );
        $this->grantSudo();

        $response = $this->controller()->body(
            $request,
            $chair->body,
        );

        // The rejected submission re-renders the page: a rendered submission returns 422, and the
        // page contains the danger flash the template consumed while rendering it.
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
                $chair->body,
            ),
        );
        self::assertSame(
            [],
            $this->dispatched,
        );
    }

    public function testAFutureAbrogationDoesNotBlockCreatingACustomGroup(): void
    {
        $chair = $this->aBodyChair();
        $chair->body->abrogationDate = new DateTimeImmutable('+1 month');
        $this->entityManager->flush();
        $this->authenticate($chair->member->lidnr);
        $this->pushRequestWithSession();
        $this->grantSudo();

        $response = $this->controller()->body(
            $this->aRequest(),
            $chair->body,
        );

        self::assertSame(
            200,
            $response->getStatusCode(),
        );
        self::assertStringContainsString(
            'create-body-group-modal',
            (string) $response->getContent(),
        );
    }

    public function testABodyChairCreatesACustomGroupAndTheSyncIsDispatched(): void
    {
        $chair = $this->aBodyChair();
        $this->authenticate($chair->member->lidnr);

        $request = $this->postFormRequest(
            '/admin/bodies/' . $chair->body->id . '/groups',
            'scim_custom_group',
            [
                'displayName' => 'Study_group',
            ],
        );
        $this->grantSudo();
        $session = $request->getSession();

        $response = $this->controller()->body(
            $request,
            $chair->body,
        );

        $this->assertRedirected($response);

        $groups = self::getContainer()->get(GroupRepository::class)->findCustomByBody(
            $chair->body,
        );
        self::assertCount(
            1,
            $groups,
        );
        $group = $groups[0];
        self::assertSame(
            'BODY_' . $chair->body->abbr . '_STUDY_GROUP',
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
            '/admin/bodies/' . $body->id . '/groups',
            'scim_custom_group',
            [
                'displayName' => 'Study_group',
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

    public function testABodyChairCannotSyncABodyGroup(): void
    {
        $chair = $this->aBodyChair();
        $group = $this->aCustomGroup($chair->body);
        $this->authenticate($chair->member->lidnr);
        $this->grantSudo();

        $request = $this->postFieldsRequest(
            '/admin/integrations/scim/sync-group',
            [
                'sourceKey' => (string) $group->sourceKey,
            ],
        );

        $this->expectException(AccessDeniedException::class);
        $this->controller()->syncGroup($request);
    }

    public function testABodyChairCannotSyncADerivedBodyGroup(): void
    {
        $chair = $this->aBodyChair();
        $this->authenticate($chair->member->lidnr);
        $this->grantSudo();

        $request = $this->postFieldsRequest(
            '/admin/integrations/scim/sync-group',
            [
                'sourceKey' => $chair->body->foundation->getHash(),
            ],
        );

        $this->expectException(AccessDeniedException::class);
        $this->controller()->syncGroup($request);
    }

    public function testAnAdminCanSyncABodyCustomGroup(): void
    {
        $chair = $this->aBodyChair();
        $group = $this->aCustomGroup($chair->body);
        $this->authenticate(8000);

        $request = $this->postFieldsRequest(
            '/admin/integrations/scim/sync-group',
            [
                'sourceKey' => (string) $group->sourceKey,
            ],
        );
        self::getContainer()->get('request_stack')->push($request);
        $this->grantSudo();

        $response = $this->controller()->syncGroup($request);

        $this->assertRedirected($response);
        self::assertEquals(
            [
                new SyncGroupMessage(
                    (string) $group->sourceKey,
                ),
            ],
            $this->dispatched,
        );
    }

    public function testAGroupAdminCanSyncAnAssociationWideCustomGroup(): void
    {
        $chair = $this->aBodyChair();
        $permission = new GroupPermission($chair->body);
        $this->entityManager->persist($permission);
        $group = $this->aCustomGroup(
            null,
            'Association group',
        );
        $this->authenticate($chair->member->lidnr);

        $request = $this->postFieldsRequest(
            '/admin/integrations/scim/sync-group',
            [
                'sourceKey' => (string) $group->sourceKey,
            ],
        );
        self::getContainer()->get('request_stack')->push($request);
        $this->grantSudo();

        $response = $this->controller()->syncGroup($request);

        $this->assertRedirected($response);
        self::assertEquals(
            [
                new SyncGroupMessage(
                    (string) $group->sourceKey,
                ),
            ],
            $this->dispatched,
        );
    }

    public function testABodyChairRenamesACustomGroupAndTheSyncIsDispatched(): void
    {
        $chair = $this->aBodyChair();
        $group = $this->aCustomGroup($chair->body);
        $this->authenticate($chair->member->lidnr);

        $request = $this->postFormRequest(
            '/admin/bodies/' . $chair->body->id . '/groups/' . $group->id . '/edit',
            'scim_custom_group',
            [
                'displayName' => 'Renamed_group',
            ],
        );
        $this->grantSudo();

        $response = $this->controller()->edit(
            $request,
            $group,
            body: $group->body,
        );

        $this->assertRedirected($response);
        self::assertSame(
            'BODY_' . $chair->body->abbr . '_RENAMED_GROUP',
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

    public function testAnInvalidRenameKeepsThePersistedNameInTheBreadcrumb(): void
    {
        $chair = $this->aBodyChair();
        $prefix = 'BODY_' . $chair->body->abbr . '_';
        $group = $this->aCustomGroup(
            $chair->body,
            $prefix . 'FIRST',
        );
        $this->aCustomGroup(
            $chair->body,
            $prefix . 'SECOND',
        );
        $this->authenticate($chair->member->lidnr);

        $request = $this->postFormRequest(
            '/admin/bodies/' . $chair->body->id . '/groups/' . $group->id . '/edit',
            'scim_custom_group',
            [
                'displayName' => 'SECOND',
            ],
        );
        $this->grantSudo();

        $response = $this->controller()->edit(
            $request,
            $group,
            body: $group->body,
        );

        self::assertSame(
            Response::HTTP_UNPROCESSABLE_ENTITY,
            $response->getStatusCode(),
        );
        $content = (string) $response->getContent();
        self::assertStringContainsString(
            'aria-current="page">' . $prefix . 'FIRST',
            $content,
        );
        self::assertStringNotContainsString(
            'aria-current="page">' . $prefix . 'SECOND',
            $content,
        );
    }

    public function testTheEditPageRendersTheRenameAndMemberAddFormCsrfTokens(): void
    {
        $chair = $this->aBodyChair();
        $group = $this->aCustomGroup($chair->body);
        $this->authenticate($chair->member->lidnr);

        $session = self::getContainer()->get('session.factory')->createSession();
        $request = Request::create(
            '/admin/bodies/' . $chair->body->id . '/groups/' . $group->id . '/edit',
        );
        $request->setSession($session);
        self::getContainer()->get('request_stack')->push($request);
        $this->grantSudo();

        $response = $this->controller()->edit(
            $request,
            $group,
            body: $group->body,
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
        self::assertStringNotContainsString(
            'Nested groups',
            $content,
        );
    }

    public function testTheNestedGroupSearchMatchesNamesAndExcludesTheGroupAndItsChildren(): void
    {
        $group = $this->aCustomGroup(
            null,
            'Parent group',
        );
        $child = $this->aCustomGroup(
            null,
            'Nested child',
        );
        $group->addNestedGroup($child);
        $this->entityManager->flush();
        $this->authenticate(8000);

        $this->aSessionRequest(
            '/admin/groups/' . $group->id . '/nested/search',
        );
        $this->grantSudo();

        $matches = $this->payload(
            $this->controller()->searchNestedGroups(
                $group,
                'BOARD',
            ),
        );
        self::assertNotSame(
            [],
            $matches,
        );
        foreach ($matches as $match) {
            self::assertTrue(
                false !== stripos(
                    $match['displayName'],
                    'BOARD',
                ),
            );
        }

        $sourceKeys = array_column(
            $matches,
            'sourceKey',
        );
        self::assertNotContains(
            $group->sourceKey,
            $sourceKeys,
        );
        self::assertNotContains(
            $child->sourceKey,
            $sourceKeys,
        );
        self::assertSame(
            [],
            $this->payload(
                $this->controller()->searchNestedGroups(
                    $group,
                    'Parent',
                ),
            ),
        );
        self::assertSame(
            [],
            $this->payload(
                $this->controller()->searchNestedGroups(
                    $group,
                    'B',
                ),
            ),
        );

        $chair = $this->aBodyChair();
        $bodyGroup = $this->aCustomGroup(
            $chair->body,
            'Body group',
        );
        self::assertSame(
            [],
            $this->payload(
                $this->controller()->searchNestedGroups(
                    $bodyGroup,
                    'Body',
                ),
            ),
        );
    }

    public function testAMemberIsAddedToAndRemovedFromACustomGroup(): void
    {
        $chair = $this->aBodyChair();
        $group = $this->aCustomGroup($chair->body);
        $this->authenticate($chair->member->lidnr);

        $member = self::getContainer()->get(MemberRepository::class)->find(
            MemberPopulationFixture::ORDINARY,
        );
        self::assertNotNull($member);

        $addRequest = $this->postFormRequest(
            '/admin/bodies/' . $chair->body->id . '/groups/' . $group->id . '/members',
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
            $group->body,
        );

        self::assertTrue($group->isMember($member->lidnr));
        self::assertCount(
            1,
            $this->dispatched,
        );

        // The membership is stored, so a fresh read of the group contains the member.
        $this->entityManager->clear();
        $stored = self::getContainer()->get(GroupRepository::class)->find($group->id);
        self::assertNotNull($stored);
        self::assertTrue($stored->isMember($member->lidnr));

        $this->dispatched = [];
        $this->controller()->removeMember(
            $stored,
            $member->lidnr,
            $stored->body,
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

    public function testDeletingACustomGroupDeletesItsRemoteObjectAndResyncsFormerAncestors(): void
    {
        $group = $this->aCustomGroup(
            null,
            'Doomed group',
        );
        $group->scimId = 'remote-doomed';
        $parent = $this->aCustomGroup(
            null,
            'Former parent',
        );
        $parent->addNestedGroup($group);
        $this->entityManager->flush();
        $this->authenticate(8000);
        $this->pushRequestWithSession();
        $this->grantSudo();

        $groupId = $group->id;
        $this->controller()->delete(
            $group,
            null,
        );

        self::assertNull(self::getContainer()->get(GroupRepository::class)->find($groupId));
        self::assertEqualsCanonicalizing(
            [
                new DeleteGroupMessage('remote-doomed'),
                new SyncGroupMessage((string) $parent->sourceKey),
            ],
            $this->dispatched,
        );
    }

    public function testAHiddenMemberCannotBeAddedToACustomGroup(): void
    {
        $chair = $this->aBodyChair();
        $group = $this->aCustomGroup($chair->body);
        $this->authenticate($chair->member->lidnr);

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
            '/admin/bodies/' . $chair->body->id . '/groups/' . $group->id . '/members',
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
            $group->body,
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

    public function testAnAssociationWideGroupCanContainAnotherGroup(): void
    {
        $group = $this->aCustomGroup(
            null,
            'Parent group',
        );
        $child = $this->aCustomGroup(
            null,
            'Child group',
        );
        $this->authenticate(8000);

        $request = $this->postFieldsRequest(
            '/admin/groups/' . $group->id . '/nested',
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
        $group = $this->aCustomGroup(
            null,
            'Cycle parent',
        );
        $child = $this->aCustomGroup(
            null,
            'Cycle child',
        );
        $group->addNestedGroup($child);
        $this->entityManager->flush();
        $this->authenticate(8000);

        $request = $this->postFieldsRequest(
            '/admin/groups/' . $child->id . '/nested',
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
        $body = self::getContainer()->get(BodyRepository::class)->findAllForSyncSelect()[0];
        self::assertNotNull($body);
        $group = $this->aCustomGroup(null);
        $this->authenticate(8000);

        $sourceKey = $body->foundation->getHash();

        // A derived group gets its row on the first push; the seed contains no rows, so the
        // containment has to create this one.
        self::assertNull(
            self::getContainer()->get(GroupRepository::class)->findOneBy(
                [
                    'sourceKey' => $sourceKey,
                ],
            ),
        );

        $request = $this->postFieldsRequest(
            '/admin/groups/' . $group->id . '/nested',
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

    public function testABodyGroupCannotContainAGroup(): void
    {
        $chair = $this->aBodyChair();
        $group = $this->aCustomGroup(
            $chair->body,
            'Own body group',
        );
        $other = $this->aCustomGroup(
            null,
            'Association group',
        );
        $this->authenticate($chair->member->lidnr);

        $request = $this->postFieldsRequest(
            '/admin/groups/' . $group->id . '/nested',
            [
                'child' => (string) $other->sourceKey,
            ],
        );
        $this->grantSudo();

        $this->controller()->addNestedGroup(
            $request,
            $group,
        );

        self::assertFalse($group->hasNestedGroup($other));
        self::assertSame(
            [],
            $this->dispatched,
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

    /**
     * @return array<array-key, mixed>
     */
    private function payload(JsonResponse $response): array
    {
        self::assertSame(
            Response::HTTP_OK,
            $response->getStatusCode(),
        );

        $payload = json_decode(
            (string) $response->getContent(),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        self::assertIsArray($payload);

        return $payload;
    }

    private function controller(): ScimGroupController
    {
        $container = self::getContainer();

        $controller = new ScimGroupController(
            $container->get(GroupRepository::class),
            $container->get(MemberRepository::class),
            $container->get(ScimGroupResolver::class),
            $container->get(ScimGroupCatalog::class),
            $container->get(ScimGroupMembership::class),
            new ScimCustomGroupService(
                $this->entityManager,
                $this->bus,
            ),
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

    private function anActiveBodyNotInstalledIn(
        BodyMember $installation,
    ): Body {
        foreach (self::getContainer()->get(BodyRepository::class)->findAllForSyncSelect() as $body) {
            if ($body->id === $installation->body->id) {
                continue;
            }

            $installed = false;
            foreach ($installation->member->getCurrentBodyInstallations() as $other) {
                if ($other->body->id === $body->id) {
                    $installed = true;

                    break;
                }
            }

            if (!$installed) {
                return $body;
            }
        }

        self::markTestSkipped('The seed must have a body the member is not installed in.');
    }

    private function anOrdinaryInstallation(): BodyMember
    {
        foreach (self::getContainer()->get(BodyMemberRepository::class)->findAll() as $installation) {
            if (
                !$installation->isCurrent()
                || in_array(
                    $installation->function,
                    [
                        InstallationFunctions::Chair,
                        InstallationFunctions::Secretary,
                        InstallationFunctions::InactiveMember,
                    ],
                    true,
                )
            ) {
                continue;
            }

            $isChairOrSecretaryHere = false;
            foreach ($installation->member->getCurrentBodyInstallations() as $other) {
                if (
                    $other->body->id === $installation->body->id
                    && in_array(
                        $other->function,
                        [
                            InstallationFunctions::Chair,
                            InstallationFunctions::Secretary,
                        ],
                        true,
                    )
                ) {
                    $isChairOrSecretaryHere = true;

                    break;
                }
            }

            if (!$isChairOrSecretaryHere) {
                return $installation;
            }
        }

        self::markTestSkipped('The seed must have an ordinary body member.');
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
