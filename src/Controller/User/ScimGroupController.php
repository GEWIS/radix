<?php

declare(strict_types=1);

namespace App\Controller\User;

use App\Entity\Application\Enums\AlertTypes;
use App\Entity\Association\Body;
use App\Entity\User\Enums\UserRoles;
use App\Entity\User\Group;
use App\Form\Register\MemberLookupType;
use App\Form\User\ScimCustomGroupType;
use App\Message\Scim\DeleteGroupMessage;
use App\Message\Scim\SyncGroupMessage;
use App\Repository\Association\MemberRepository;
use App\Repository\User\GroupRepository;
use App\Security\User\ScimGroupVoter;
use App\Security\User\SudoVoter;
use App\Service\Scim\ScimCustomGroupService;
use App\Service\Scim\ScimGroupCatalog;
use App\Service\Scim\ScimGroupKey;
use App\Service\Scim\ScimGroupMembership;
use App\Service\Scim\ScimGroupResolver;
use App\ViewModel\Scim\ScimBodyGroupRow;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

use function array_shift;
use function count;
use function mb_strlen;
use function mb_strtolower;
use function str_contains;
use function trim;
use function uasort;

/**
 * The custom SCIM groups of a body: the body's derived groups listed read-only (their
 * membership comes from the register, and there is nothing to manage) and the custom groups
 * fully managed, with their membership and the groups they contain. Members installed in a body,
 * the board and the administrators view its groups; the body's chair and secretary manage the
 * body's groups and the administrators manage every group. Every write is behind a
 * sudo grant. An abrogated body takes no new custom groups, and its derived groups are not
 * synced.
 *
 * The page only dispatches; handlers perform the SCIM requests after the response is sent.
 * Deleting a custom group queues its remote deletion and resyncs every containing custom group.
 */
#[IsGranted(
    attribute: UserRoles::ActiveMember->value,
    message: 'You are not allowed to manage SCIM groups.',
)]
class ScimGroupController extends AbstractController
{
    public function __construct(
        private readonly GroupRepository $groupRepository,
        private readonly MemberRepository $memberRepository,
        private readonly ScimGroupResolver $groupResolver,
        private readonly ScimGroupCatalog $catalog,
        private readonly ScimGroupMembership $groupMembership,
        private readonly ScimCustomGroupService $customGroups,
        private readonly MessageBusInterface $messageBus,
        #[Autowire(service: 'doctrine.orm.application_entity_manager')]
        private readonly EntityManagerInterface $entityManager,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: '/admin/bodies/groups',
        name: 'admin/bodies/groups',
        methods: ['GET'],
    )]
    public function index(): Response
    {
        $this->denyAccessUnlessGranted(ScimGroupVoter::VIEW);

        return $this->render('user/admin/scim-groups.html.twig');
    }

    #[Route(
        path: '/admin/bodies/{body}/groups',
        name: 'admin/bodies/groups/body',
        requirements: [
            'body' => '\d+',
        ],
        methods: [
            'GET',
            'POST',
        ],
    )]
    public function body(
        Request $request,
        Body $body,
    ): Response {
        $this->denyAccessUnlessGranted(
            ScimGroupVoter::VIEW,
            $body,
        );
        $mayManage = $this->isGranted(
            ScimGroupVoter::MANAGE,
            $body,
        );

        $form = null;
        // An abrogated body takes no new custom groups, for anyone: its derived groups are
        // not synced.
        if (
            $mayManage
            && !$body->isAbrogated()
            && $this->isGranted(SudoVoter::ATTRIBUTE)
        ) {
            $group = new Group(
                displayName: '',
                derived: false,
                body: $body,
            );
            $form = $this->createForm(
                ScimCustomGroupType::class,
                $group,
            );
            $form->handleRequest($request);

            if (
                $form->isSubmitted()
                && $form->isValid()
            ) {
                $this->customGroups->create($group);

                $this->addFlash(
                    AlertTypes::Success->value,
                    $this->translator->trans('The group has been created.'),
                );

                return $this->redirectToRoute(
                    'admin/bodies/groups/body',
                    [
                        'body' => $body->id,
                    ],
                );
            }

            if ($form->isSubmitted()) {
                $this->addFlash(
                    AlertTypes::Danger->value,
                    $this->translator->trans('The group could not be created.'),
                );
            }
        }

        $customGroups = $this->groupRepository->findCustomByBody($body);
        $memberCounts = [];
        foreach ($customGroups as $customGroup) {
            $memberCounts[(int) $customGroup->id] = count(
                $this->groupMembership->memberLidnrs($customGroup),
            );
        }

        return $this->render(
            'user/admin/scim-group-body.html.twig',
            [
                'body' => $body,
                'form' => $form,
                'mayManage' => $mayManage,
                'prefix' => ScimGroupKey::bodyPrefix($body->abbr),
                'derivedGroups' => $this->derivedGroups(
                    $body,
                ),
                'customGroups' => $customGroups,
                'memberCounts' => $memberCounts,
            ],
        );
    }

    #[Route(
        path: '/admin/bodies/{body}/groups/{group}/edit',
        name: 'admin/bodies/groups/edit',
        requirements: [
            'body' => '\d+',
            'group' => '\d+',
        ],
        methods: [
            'GET',
            'POST',
        ],
    )]
    #[Route(
        path: '/admin/groups/{group}/edit',
        name: 'admin/groups/edit',
        requirements: [
            'group' => '\d+',
        ],
        methods: [
            'GET',
            'POST',
        ],
    )]
    public function edit(
        Request $request,
        Group $group,
        ?Body $body = null,
    ): Response {
        $this->denyAccessUnlessGranted(
            ScimGroupVoter::MANAGE,
            $group,
        );
        $this->denyAccessUnlessGranted(SudoVoter::ATTRIBUTE);
        $this->assertGroupMatchesBody(
            $group,
            $body,
        );

        $originalDisplayName = $group->displayName;

        $form = $this->createForm(
            ScimCustomGroupType::class,
            $group,
        );
        $form->handleRequest($request);

        if (
            $form->isSubmitted()
            && $form->isValid()
        ) {
            $this->entityManager->flush();

            $this->dispatchWithParents($group);

            $this->addFlash(
                AlertTypes::Success->value,
                $this->translator->trans('The group has been saved.'),
            );

            return $this->redirectToRoute(
                $this->editRouteName($group),
                $this->editRouteParams($group),
            );
        }

        return $this->render(
            'user/admin/scim-group-edit.html.twig',
            [
                'group' => $group,
                'originalDisplayName' => $originalDisplayName,
                'form' => $form,
                'maySync' => $this->maySync($group),
                'prefix' => ScimGroupKey::customPrefix($group->body?->abbr),
            ],
        );
    }

    #[Route(
        path: '/admin/groups/{group}/nested/search',
        name: 'admin/groups/nested-search',
        requirements: [
            'group' => '\d+',
        ],
        methods: ['GET'],
    )]
    public function searchNestedGroups(
        Group $group,
        #[MapQueryParameter]
        string $q = '',
    ): JsonResponse {
        $this->denyAccessUnlessGranted(
            ScimGroupVoter::MANAGE,
            $group,
        );
        $this->denyAccessUnlessGranted(SudoVoter::ATTRIBUTE);

        if (null !== $group->body) {
            return new JsonResponse([]);
        }

        $query = mb_strtolower(trim($q));
        if (mb_strlen($query) < 2) {
            return new JsonResponse([]);
        }

        $matches = [];
        foreach ($this->nestedGroupCandidates($group) as $candidate) {
            if (
                !str_contains(
                    mb_strtolower($candidate['displayName']),
                    $query,
                )
            ) {
                continue;
            }

            $matches[] = $candidate;
            if (count($matches) >= 25) {
                break;
            }
        }

        return new JsonResponse($matches);
    }

    #[Route(
        path: '/admin/bodies/{body}/groups/{group}/members',
        name: 'admin/bodies/groups/member-add',
        requirements: [
            'body' => '\d+',
            'group' => '\d+',
        ],
        methods: ['POST'],
    )]
    #[Route(
        path: '/admin/groups/{group}/members',
        name: 'admin/groups/member-add',
        requirements: [
            'group' => '\d+',
        ],
        methods: ['POST'],
    )]
    public function addMember(
        Request $request,
        Group $group,
        ?Body $body = null,
    ): Response {
        $this->denyAccessUnlessGranted(
            ScimGroupVoter::MANAGE,
            $group,
        );
        $this->denyAccessUnlessGranted(SudoVoter::ATTRIBUTE);
        $this->assertGroupMatchesBody(
            $group,
            $body,
        );

        $form = $this->createForm(MemberLookupType::class);
        $form->handleRequest($request);

        if (
            $form->isSubmitted()
            && $form->isValid()
        ) {
            // The picker resolves the register's member; the group's membership is the
            // projection's, which contains every member the register has.
            $picked = $form->getData();
            $member = null !== $picked
                ? $this->memberRepository->findSimple(
                    $picked->lidnr,
                )
                : null;

            if (null === $member) {
                $this->addFlash(
                    AlertTypes::Danger->value,
                    $this->translator->trans('There is no member with that membership number.'),
                );
            } elseif (
                [] === $this->memberRepository->findActiveLidnrs(
                    [$member->lidnr],
                )
            ) {
                $this->addFlash(
                    AlertTypes::Danger->value,
                    $this->translator->trans(
                        'A hidden, expired or deleted member cannot be added to a group.',
                    ),
                );
            } elseif ($group->isMember($member->lidnr)) {
                $this->addFlash(
                    AlertTypes::Danger->value,
                    $this->translator->trans(
                        '%name% is already a member of the group.',
                        [
                            '%name%' => $member->getFullName(),
                        ],
                    ),
                );
            } else {
                $group->addMember($member);
                $this->entityManager->flush();

                $this->dispatchWithParents($group);

                $this->addFlash(
                    AlertTypes::Success->value,
                    $this->translator->trans(
                        '%name% has been added to the group.',
                        [
                            '%name%' => $member->getFullName(),
                        ],
                    ),
                );
            }
        } else {
            $this->addFlash(
                AlertTypes::Danger->value,
                $this->translator->trans('The member could not be added.'),
            );
        }

        return $this->redirectToRoute(
            $this->editRouteName($group),
            $this->editRouteParams($group),
        );
    }

    #[Route(
        path: '/admin/bodies/{body}/groups/{group}/members/{lidnr}/remove',
        name: 'admin/bodies/groups/member-remove',
        requirements: [
            'body' => '\d+',
            'group' => '\d+',
            'lidnr' => '\d+',
        ],
        methods: ['POST'],
    )]
    #[Route(
        path: '/admin/groups/{group}/members/{lidnr}/remove',
        name: 'admin/groups/member-remove',
        requirements: [
            'group' => '\d+',
            'lidnr' => '\d+',
        ],
        methods: ['POST'],
    )]
    #[IsCsrfTokenValid(
        id: new Expression(
            '"scim_group_member_remove-" ~ args["group"].id ~ "-" ~ args["lidnr"]',
        ),
        tokenKey: '_csrf_token',
    )]
    public function removeMember(
        Group $group,
        int $lidnr,
        ?Body $body = null,
    ): Response {
        $this->denyAccessUnlessGranted(
            ScimGroupVoter::MANAGE,
            $group,
        );
        $this->denyAccessUnlessGranted(SudoVoter::ATTRIBUTE);
        $this->assertGroupMatchesBody(
            $group,
            $body,
        );

        $member = $this->memberRepository->findSimple($lidnr);
        if (
            null !== $member
            && $group->isMember($lidnr)
        ) {
            $group->removeMember($member);
            $this->entityManager->flush();

            $this->dispatchWithParents($group);

            $this->addFlash(
                AlertTypes::Success->value,
                $this->translator->trans(
                    '%name% has been removed from the group.',
                    [
                        '%name%' => $member->getFullName(),
                    ],
                ),
            );
        }

        return $this->redirectToRoute(
            $this->editRouteName($group),
            $this->editRouteParams($group),
        );
    }

    #[Route(
        path: '/admin/bodies/{body}/groups/{group}/delete',
        name: 'admin/bodies/groups/delete',
        requirements: [
            'body' => '\d+',
            'group' => '\d+',
        ],
        methods: ['POST'],
    )]
    #[Route(
        path: '/admin/groups/{group}/delete',
        name: 'admin/groups/delete',
        requirements: [
            'group' => '\d+',
        ],
        methods: ['POST'],
    )]
    #[IsCsrfTokenValid(
        id: new Expression(
            '"scim_group_delete-" ~ args["group"].id',
        ),
        tokenKey: '_csrf_token',
    )]
    public function delete(
        Group $group,
        ?Body $body = null,
    ): Response {
        $this->denyAccessUnlessGranted(
            ScimGroupVoter::MANAGE,
            $group,
        );
        $this->denyAccessUnlessGranted(SudoVoter::ATTRIBUTE);
        $this->assertGroupMatchesBody(
            $group,
            $body,
        );

        $body = $group->body;
        $scimId = $group->scimId;
        $ancestors = null !== $group->id
            ? $this->groupRepository->findAncestorSourceKeys($group->id)
            : [];

        $this->entityManager->remove($group);
        $this->entityManager->flush();

        if (null !== $scimId) {
            $this->messageBus->dispatch(new DeleteGroupMessage($scimId));
        }

        foreach ($ancestors as $ancestorKey) {
            $this->messageBus->dispatch(new SyncGroupMessage($ancestorKey));
        }

        $this->addFlash(
            AlertTypes::Success->value,
            $this->translator->trans('The group has been deleted.'),
        );

        return null !== $body
            ? $this->redirectToRoute(
                'admin/bodies/groups/body',
                [
                    'body' => $body->id,
                ],
            )
            : $this->redirectToRoute('admin/groups');
    }

    #[Route(
        path: '/admin/groups/{group}/nested',
        name: 'admin/groups/nested-add',
        requirements: [
            'group' => '\d+',
        ],
        methods: ['POST'],
    )]
    #[IsCsrfTokenValid(
        id: new Expression(
            '"scim_group_nested_add-" ~ args["group"].id',
        ),
        tokenKey: '_csrf_token',
    )]
    public function addNestedGroup(
        Request $request,
        Group $group,
    ): Response {
        $this->denyAccessUnlessGranted(
            ScimGroupVoter::MANAGE,
            $group,
        );
        $this->denyAccessUnlessGranted(SudoVoter::ATTRIBUTE);

        if (null !== $group->body) {
            $this->addFlash(
                AlertTypes::Danger->value,
                $this->translator->trans('The group could not be added.'),
            );

            return $this->redirectToRoute(
                $this->editRouteName($group),
                $this->editRouteParams($group),
            );
        }

        $childKey = $request->request->getString('child');
        $child = $this->groupRepository->findOneBy(
            [
                'sourceKey' => $childKey,
            ],
        );
        if (null === $child) {
            // A derived group the sync has not pushed yet has no row of its own; the
            // containment creates the row, as the first push would.
            $resolved = $this->groupResolver->resolve($childKey);
            $materialized = null !== $resolved
                ? $this->catalog->groupFor(
                    $childKey,
                    $resolved->displayName,
                )
                : null;
            if (null !== $materialized) {
                $child = $materialized;
                $this->entityManager->persist($child);
                $this->entityManager->flush();
            }
        }

        if (
            null === $child
            || $child->id === $group->id
            || $this->containsAncestor(
                $group,
                $child,
            )
        ) {
            $this->addFlash(
                AlertTypes::Danger->value,
                $this->translator->trans('The group could not be added.'),
            );
        } elseif ($group->hasNestedGroup($child)) {
            $this->addFlash(
                AlertTypes::Danger->value,
                $this->translator->trans(
                    '%name% is already contained in the group.',
                    [
                        '%name%' => $child->displayName,
                    ],
                ),
            );
        } else {
            $group->addNestedGroup($child);
            $this->entityManager->flush();

            $this->dispatchWithParents($group);

            $this->addFlash(
                AlertTypes::Success->value,
                $this->translator->trans(
                    '%name% has been added to the group.',
                    [
                        '%name%' => $child->displayName,
                    ],
                ),
            );
        }

        return $this->redirectToRoute(
            $this->editRouteName($group),
            $this->editRouteParams($group),
        );
    }

    #[Route(
        path: '/admin/groups/{group}/nested/{child}/remove',
        name: 'admin/groups/nested-remove',
        requirements: [
            'group' => '\d+',
            'child' => '\d+',
        ],
        methods: ['POST'],
    )]
    #[IsCsrfTokenValid(
        id: new Expression(
            '"scim_group_nested_remove-" ~ args["group"].id ~ "-" ~ args["child"]',
        ),
        tokenKey: '_csrf_token',
    )]
    public function removeNestedGroup(
        Group $group,
        int $child,
    ): Response {
        $this->denyAccessUnlessGranted(
            ScimGroupVoter::MANAGE,
            $group,
        );
        $this->denyAccessUnlessGranted(SudoVoter::ATTRIBUTE);

        $childGroup = $this->groupRepository->find($child);
        if (
            null !== $childGroup
            && $group->hasNestedGroup($childGroup)
        ) {
            $group->removeNestedGroup($childGroup);
            $this->entityManager->flush();

            $this->dispatchWithParents($group);

            $this->addFlash(
                AlertTypes::Success->value,
                $this->translator->trans(
                    '%name% has been removed from the group.',
                    [
                        '%name%' => $childGroup->displayName,
                    ],
                ),
            );
        }

        return $this->redirectToRoute(
            $this->editRouteName($group),
            $this->editRouteParams($group),
        );
    }

    /**
     * The body's derived groups, resolved from the register on every render: the name and the
     * member count come from the resolver, and the SCIM state from the row, null until the
     * first push.
     *
     * @return list<ScimBodyGroupRow>
     */
    private function derivedGroups(Body $body): array
    {
        $sourceKeys = $this->groupResolver->refsForBody(
            $body->foundation->getHash(),
        );

        $rows = [];
        foreach (
            $this->groupRepository->findBy(
                [
                    'sourceKey' => $sourceKeys,
                ],
            ) as $group
        ) {
            $rows[(string) $group->sourceKey] = $group;
        }

        $groups = [];
        foreach ($sourceKeys as $sourceKey) {
            $resolved = $this->groupResolver->resolve($sourceKey);
            if (null === $resolved) {
                continue;
            }

            $groups[] = new ScimBodyGroupRow(
                sourceKey: $sourceKey,
                displayName: $resolved->displayName,
                memberCount: count($resolved->memberLidnrs),
                scimId: ($rows[$sourceKey] ?? null)?->scimId,
                scimSyncedAt: ($rows[$sourceKey] ?? null)?->scimSyncedAt,
            );
        }

        return $groups;
    }

    #[IsCsrfTokenValid(
        id: 'scim_sync_group',
        tokenKey: '_csrf_token',
    )]
    #[Route(
        path: '/admin/bodies/{body}/groups/{group}/sync',
        name: 'admin/bodies/groups/sync',
        requirements: [
            'body' => '\d+',
            'group' => '\d+',
        ],
        methods: ['POST'],
    )]
    #[Route(
        path: '/admin/groups/{group}/sync',
        name: 'admin/groups/sync',
        requirements: [
            'group' => '\d+',
        ],
        methods: ['POST'],
    )]
    #[Route(
        path: '/admin/integrations/scim/sync-group',
        name: 'admin/integrations/scim/sync-group',
        methods: ['POST'],
    )]
    public function syncGroup(
        Request $request,
        ?Group $group = null,
        ?Body $body = null,
    ): Response {
        if (null !== $group) {
            $this->assertGroupMatchesBody(
                $group,
                $body,
            );
        }

        $sourceKey = null !== $group
            ? (string) $group->sourceKey
            : $request->request->getString('sourceKey');
        $group ??= '' !== $sourceKey
            ? $this->groupRepository->findOneBy(['sourceKey' => $sourceKey])
            : null;

        if (
            null !== $group
            && !$group->derived
        ) {
            if (null === $group->body) {
                $this->denyAccessUnlessGranted(
                    ScimGroupVoter::MANAGE,
                    $group,
                );
            } else {
                $this->denyAccessUnlessGranted(UserRoles::Admin->value);
            }
        } else {
            $this->denyAccessUnlessGranted(UserRoles::Admin->value);

            $resolved = '' !== $sourceKey
                ? $this->groupResolver->resolve($sourceKey)
                : null;
            if (null === $resolved) {
                $this->addFlash(
                    AlertTypes::Danger->value,
                    $this->translator->trans('That group does not exist.'),
                );

                return $this->redirectToRoute('admin/integrations/scim');
            }

            $linked = $this->catalog->groupFor(
                $sourceKey,
                $resolved->displayName,
            );
            if (null === $linked) {
                $this->addFlash(
                    AlertTypes::Danger->value,
                    $this->translator->trans('That group does not exist.'),
                );

                return $this->redirectToRoute('admin/integrations/scim');
            }
        }

        $this->denyAccessUnlessGranted(SudoVoter::ATTRIBUTE);

        if (null !== $group) {
            $this->dispatchWithParents($group);
        } else {
            $this->messageBus->dispatch(new SyncGroupMessage($sourceKey));
        }

        $this->addFlash(
            AlertTypes::Success->value,
            $this->translator->trans('The group has been queued for syncing.'),
        );

        $redirectGroup = $request->request->getInt('redirectGroup');
        if ($redirectGroup > 0) {
            $redirect = $group ?? $this->groupRepository->find($redirectGroup);
            if (null !== $redirect) {
                return $this->redirectToRoute(
                    $this->editRouteName($redirect),
                    $this->editRouteParams($redirect),
                );
            }
        }

        $redirectBody = $request->request->getInt('redirectBody');
        if ($redirectBody > 0) {
            return $this->redirectToRoute(
                'admin/bodies/groups/body',
                ['body' => $redirectBody],
            );
        }

        return $this->redirectToRoute('admin/integrations/scim');
    }

    private function assertGroupMatchesBody(
        Group $group,
        ?Body $body,
    ): void {
        if (
            null !== $group->body
            && (
                null === $body
                || $group->body->id !== $body->id
            )
        ) {
            throw $this->createNotFoundException();
        }

        if (
            null === $group->body
            && null !== $body
        ) {
            throw $this->createNotFoundException();
        }
    }

    private function editRouteName(Group $group): string
    {
        return null !== $group->body
            ? 'admin/bodies/groups/edit'
            : 'admin/groups/edit';
    }

    /**
     * @return array{body?: int|null, group: int|null}
     */
    private function editRouteParams(Group $group): array
    {
        $params = [
            'group' => $group->id,
        ];
        if (null !== $group->body) {
            $params['body'] = $group->body->id;
        }

        return $params;
    }

    /**
     * Whether the group may be synced manually. Only administrators sync any group; a group
     * administrator may sync the association-wide custom groups they manage.
     */
    private function maySync(Group $group): bool
    {
        if ($this->isGranted(UserRoles::Admin->value)) {
            return true;
        }

        return !$group->derived
            && null === $group->body
            && $this->isGranted(
                ScimGroupVoter::MANAGE,
                $group,
            );
    }

    /**
     * The groups the nested-group autocomplete offers, sorted by display name: every group the
     * sync produces, the rows that exist and the derived groups the resolver knows. The group
     * itself and the groups it already contains are left out.
     *
     * @return list<array{sourceKey: string, displayName: string}>
     */
    private function nestedGroupCandidates(Group $group): array
    {
        $candidates = [];
        foreach ($this->groupRepository->findAll() as $candidate) {
            if (null === $candidate->sourceKey) {
                continue;
            }

            $candidates[$candidate->sourceKey] = $candidate->displayName;
        }

        foreach ($this->groupResolver->allSourceKeys() as $sourceKey) {
            if (isset($candidates[$sourceKey])) {
                continue;
            }

            $candidates[$sourceKey] = $this->groupResolver->displayName($sourceKey) ?? $sourceKey;
        }

        unset($candidates[(string) $group->sourceKey]);
        foreach ($group->getMemberships() as $membership) {
            unset($candidates[(string) $membership->childGroup?->sourceKey]);
        }

        uasort(
            $candidates,
            static fn (string $a, string $b): int => $a <=> $b,
        );

        $list = [];
        foreach ($candidates as $sourceKey => $displayName) {
            $list[] = [
                'sourceKey' => (string) $sourceKey,
                'displayName' => $displayName,
            ];
        }

        return $list;
    }

    /**
     * Syncs the group and every group that contains it, at any depth: the source contains the
     * union of the memberships, so a change reaches the groups the change composes.
     */
    private function dispatchWithParents(Group $group): void
    {
        if (null === $group->sourceKey) {
            return;
        }

        $this->messageBus->dispatch(new SyncGroupMessage($group->sourceKey));
        foreach ($this->groupRepository->findAncestorSourceKeys((int) $group->id) as $parentKey) {
            $this->messageBus->dispatch(new SyncGroupMessage($parentKey));
        }
    }

    /**
     * Whether the group already reaches the parent downwards: containing it again would close a
     * cycle the union of memberships cannot resolve.
     */
    private function containsAncestor(
        Group $parent,
        Group $child,
    ): bool {
        if (null === $child->id) {
            return false;
        }

        $seen = [];
        $queue = [$child->id];
        while ([] !== $queue) {
            $currentId = array_shift($queue);
            if (
                null === $currentId
                || isset($seen[$currentId])
            ) {
                continue;
            }

            $seen[$currentId] = true;
            foreach ($this->groupRepository->findChildIds($currentId) as $childId) {
                if ($childId === $parent->id) {
                    return true;
                }

                $queue[] = $childId;
            }
        }

        return false;
    }
}
