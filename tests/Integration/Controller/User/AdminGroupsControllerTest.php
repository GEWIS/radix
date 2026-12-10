<?php

declare(strict_types=1);

namespace App\Tests\Integration\Controller\User;

use App\Controller\User\AdminGroupsController;
use App\Entity\User\Group;
use App\Entity\User\GroupPermission;
use App\Message\Scim\SyncGroupMessage;
use App\Repository\Association\BodyRepository;
use App\Repository\User\GroupPermissionRepository;
use App\Tests\Integration\DatabaseTestCase;
use App\Tests\Support\BuildsScimAdministration;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The administration's groups page: the association-wide custom groups and the bodies allowed to
 * have them. The actions are invoked directly with the current user set on the token storage, as
 * the body groups' test does: the HTTP boundary itself is left to the browser-level suite.
 */
final class AdminGroupsControllerTest extends DatabaseTestCase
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

    public function testTheIndexRendersTheGroupsOverviewAndTheCreateModal(): void
    {
        $this->authenticate(8000);
        $this->pushRequestWithSession();
        $this->grantSudo();

        $response = $this->controller()->index();

        $content = (string) $response->getContent();
        self::assertSame(
            200,
            $response->getStatusCode(),
        );
        self::assertStringContainsString(
            'Search by name',
            $content,
        );
        self::assertStringContainsString(
            'create-group-modal',
            $content,
        );
        self::assertStringNotContainsString(
            'Bodies allowed to have association-wide groups',
            $content,
        );
    }

    public function testThePermissionsPageListsTheBodiesWithTheirToggle(): void
    {
        $this->authenticate(8000);
        $this->pushRequestWithSession();

        $response = $this->controller()->permissions(
            1,
            10,
        );

        $content = (string) $response->getContent();
        self::assertSame(
            200,
            $response->getStatusCode(),
        );
        self::assertStringContainsString(
            'Bodies allowed to have association-wide groups',
            $content,
        );
        self::assertStringContainsString(
            '/admin/groups/permissions/',
            $content,
        );
    }

    public function testThePermissionsPagePaginatesTheBodies(): void
    {
        $this->authenticate(8000);
        $this->pushRequestWithSession();

        // The seed holds more bodies than one page: the first body of the first page is absent
        // from the second, and the page counter marks the second.
        $firstBody = self::getContainer()->get(BodyRepository::class)->findAllForSyncSelect()[0];

        $first = $this->controller()->permissions(
            1,
            10,
        );
        $firstContent = (string) $first->getContent();
        self::assertStringContainsString(
            '/admin/groups/permissions/' . $firstBody->id,
            $firstContent,
        );

        $second = $this->controller()->permissions(
            2,
            10,
        );
        $secondContent = (string) $second->getContent();
        self::assertStringNotContainsString(
            '/admin/groups/permissions/' . $firstBody->id,
            $secondContent,
        );
        self::assertStringContainsString(
            'Page 2 of',
            $secondContent,
        );
    }

    public function testThePermissionsPageIsRefusedForANonAdmin(): void
    {
        $installation = $this->aKeyholder();
        $permission = new GroupPermission($installation->body);
        $this->entityManager->persist($permission);
        $this->entityManager->flush();
        $this->authenticate($installation->member->lidnr);
        $this->pushRequestWithSession();

        self::expectException(
            AccessDeniedException::class,
        );
        $this->controller()->permissions(
            1,
            10,
        );
    }

    public function testTheCreateFormRendersItsCsrfToken(): void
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
            'scim_custom_group[_csrf_token]',
            (string) $response->getContent(),
        );
    }

    public function testCreatingAnAssociationWideGroupDispatchesTheSync(): void
    {
        $this->authenticate(8000);
        $request = $this->postFieldsRequest(
            '/admin/groups/create',
            [
                'scim_custom_group' => [
                    'displayName' => 'Linux users',
                    '_csrf_token' => self::getContainer()
                        ->get(CsrfTokenManagerInterface::class)
                        ->getToken('submit')
                        ->getValue(),
                ],
            ],
        );
        $this->grantSudo();

        $response = $this->controller()->create($request);

        self::assertInstanceOf(
            RedirectResponse::class,
            $response,
        );

        $group = $this->entityManager
            ->getRepository(Group::class)
            ->findOneBy(
                [
                    'displayName' => 'LINUX USERS',
                ],
            );
        self::assertNotNull($group);
        self::assertFalse($group->derived);
        self::assertNull($group->body);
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
    }

    public function testCreatingWithoutASudoGrantIsRefused(): void
    {
        $this->authenticate(8000);
        $request = $this->postFieldsRequest(
            '/admin/groups/create',
            [
                'scim_custom_group' => [
                    'displayName' => 'Linux users',
                ],
            ],
        );

        self::expectException(
            AccessDeniedException::class,
        );
        $this->controller()->create($request);
    }

    public function testThePermissionToggleGrantsAndRevokes(): void
    {
        $body = self::getContainer()->get(BodyRepository::class)->findAll()[0];
        self::assertNotNull($body);
        $this->authenticate(8000);
        $this->pushRequestWithSession();
        $this->grantSudo();

        $this->controller()->togglePermission($body);
        self::assertNotNull(
            self::getContainer()->get(GroupPermissionRepository::class)->findByOrganId(
                (int) $body->id,
            ),
        );

        $this->controller()->togglePermission($body);
        self::assertNull(
            self::getContainer()->get(GroupPermissionRepository::class)->findByOrganId(
                (int) $body->id,
            ),
        );
    }

    public function testAKeyholderWithoutSudoSeesTheIndexWithoutTheCreateModal(): void
    {
        $installation = $this->aKeyholder();
        $permission = new GroupPermission($installation->body);
        $this->entityManager->persist($permission);
        $this->entityManager->flush();
        $this->authenticate($installation->member->lidnr);
        $this->pushRequestWithSession();

        $response = $this->controller()->index();

        $content = (string) $response->getContent();
        self::assertSame(
            200,
            $response->getStatusCode(),
        );
        self::assertStringNotContainsString(
            'create-group-modal',
            $content,
        );
        self::assertStringNotContainsString(
            'scim_custom_group',
            $content,
        );
    }

    private function controller(): AdminGroupsController
    {
        $container = self::getContainer();

        $controller = new AdminGroupsController(
            $container->get(BodyRepository::class),
            $container->get(GroupPermissionRepository::class),
            $this->bus,
            $this->entityManager,
            $container->get(TranslatorInterface::class),
        );
        $controller->setContainer($container);

        return $controller;
    }
}
