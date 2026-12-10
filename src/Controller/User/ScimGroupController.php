<?php

declare(strict_types=1);

namespace App\Controller\User;

use App\Entity\Application\Enums\AlertTypes;
use App\Entity\Association\Body;
use App\Entity\User\Enums\UserRoles;
use App\Entity\User\Group;
use App\Form\Register\MemberLookupType;
use App\Form\User\ScimCustomGroupType;
use App\Message\Scim\SyncGroupMessage;
use App\Repository\Association\BodyRepository;
use App\Repository\Association\MemberRepository;
use App\Repository\User\GroupRepository;
use App\Security\User\ScimGroupVoter;
use App\Security\User\SudoVoter;
use App\Service\Scim\ScimGroupKey;
use App\Service\Scim\ScimGroupResolver;
use App\ViewModel\Scim\ScimBodyGroupRow;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

use function array_shift;
use function ceil;
use function count;
use function in_array;
use function max;
use function uasort;

/**
 * The custom SCIM groups of a body: the body's derived groups listed read-only (their
 * membership comes from the register, and there is nothing to manage) and the custom groups
 * fully managed, with their membership and the groups they contain. The body's keyholders (chair
 * and secretary) manage the body's groups and the administrators every group; every other member
 * only views. Every write is behind a sudo grant. An abrogated body takes no new custom groups:
 * its groups are the membership frozen at the abrogation, and no one adds more.
 *
 * The page only dispatches; the handlers do the work on the SCIM transport, so a save returns
 * before the source has answered. Deleting a custom group leaves its object on the source in
 * place: a SCIM DELETE removes the underlying Authentik object, and the nightly reconciliation
 * reports the orphan rather than deleting it.
 */
#[IsGranted(
    attribute: UserRoles::ActiveMember->value,
    message: 'You are not allowed to manage SCIM groups.',
)]
#[Route(path: '/admin/scim-sync')]
class ScimGroupController extends AbstractController
{
    private const array PAGE_SIZES = [
        10,
        25,
        50,
        100,
    ];

    public function __construct(
        private readonly BodyRepository $bodyRepository,
        private readonly GroupRepository $groupRepository,
        private readonly MemberRepository $memberRepository,
        private readonly ScimGroupResolver $groupResolver,
        private readonly MessageBusInterface $messageBus,
        #[Autowire(service: 'doctrine.orm.application_entity_manager')]
        private readonly EntityManagerInterface $entityManager,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: '/bodies',
        name: 'admin/scim-sync/groups',
        methods: ['GET'],
    )]
    public function index(): Response
    {
        return $this->render(
            'user/admin/scim-groups.html.twig',
            [
                'bodies' => $this->bodyRepository->findAllForSyncSelect(),
            ],
        );
    }

    #[Route(
        path: '/bodies/{body}/groups',
        name: 'admin/scim-sync/groups/body',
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
        $mayManage = $this->isGranted(
            ScimGroupVoter::MANAGE,
            $body,
        );

        $form = null;
        // An abrogated body takes no new custom groups, for anyone: its groups are the
        // membership frozen at the abrogation.
        if (
            $mayManage
            && null === $body->abrogationDate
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
                $this->denyAccessUnlessGranted(SudoVoter::ATTRIBUTE);

                $this->entityManager->persist($group);
                $this->entityManager->flush();

                // The group's key is its own id under the sync's scheme, and only known once
                // the row has an id.
                $group->sourceKey = ScimGroupKey::customExternalId(
                    (int) $group->id,
                );
                $this->entityManager->flush();

                $this->messageBus->dispatch(new SyncGroupMessage(
                    $group->sourceKey,
                ));

                $this->addFlash(
                    AlertTypes::Success->value,
                    $this->translator->trans('The group has been created.'),
                );

                return $this->redirectToRoute(
                    'admin/scim-sync/groups/body',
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

        return $this->render(
            'user/admin/scim-group-body.html.twig',
            [
                'body' => $body,
                'form' => $form,
                'mayManage' => $mayManage,
                'derivedGroups' => $this->derivedGroups(
                    $body,
                ),
                'customGroups' => $this->groupRepository->findCustomByBody($body),
                'memberCounts' => $this->groupRepository->countMembersByBody($body),
            ],
        );
    }

    #[Route(
        path: '/groups/{group}/edit',
        name: 'admin/scim-sync/groups/edit',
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
        #[MapQueryParameter]
        int $memberPage = 1,
        #[MapQueryParameter]
        int $memberPageSize = 10,
        #[MapQueryParameter]
        int $nestedPage = 1,
        #[MapQueryParameter]
        int $nestedPageSize = 10,
    ): Response {
        $this->denyAccessUnlessGranted(
            ScimGroupVoter::MANAGE,
            $group,
        );
        $this->assertCustom($group);
        $this->denyAccessUnlessGranted(SudoVoter::ATTRIBUTE);

        if (
            !in_array(
                $memberPageSize,
                self::PAGE_SIZES,
                true,
            )
        ) {
            $memberPageSize = 10;
        }

        if (
            !in_array(
                $nestedPageSize,
                self::PAGE_SIZES,
                true,
            )
        ) {
            $nestedPageSize = 10;
        }

        $memberPage = max(
            1,
            $memberPage,
        );
        $nestedPage = max(
            1,
            $nestedPage,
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
            $this->entityManager->flush();

            $this->dispatchWithParents($group);

            $this->addFlash(
                AlertTypes::Success->value,
                $this->translator->trans('The group has been saved.'),
            );

            return $this->redirectToRoute(
                'admin/scim-sync/groups/edit',
                [
                    'group' => $group->id,
                ],
            );
        }

        $memberForm = $this->createForm(MemberLookupType::class);

        $members = $this->groupRepository->paginateMembers(
            $group,
            $memberPage,
            $memberPageSize,
        );
        $contained = $this->groupRepository->paginateContainedGroups(
            $group,
            $nestedPage,
            $nestedPageSize,
        );

        return $this->render(
            'user/admin/scim-group-edit.html.twig',
            [
                'group' => $group,
                'form' => $form,
                'memberForm' => $memberForm,
                'memberMemberships' => $members['items'],
                'memberTotalCount' => $members['total'],
                'memberTotalPages' => max(
                    1,
                    (int) ceil(
                        $members['total'] / $memberPageSize,
                    ),
                ),
                'memberPage' => $memberPage,
                'memberPageSize' => $memberPageSize,
                'containedGroups' => $contained['items'],
                'containedTotalCount' => $contained['total'],
                'containedTotalPages' => max(
                    1,
                    (int) ceil(
                        $contained['total'] / $nestedPageSize,
                    ),
                ),
                'nestedPage' => $nestedPage,
                'nestedPageSize' => $nestedPageSize,
                'candidates' => $this->nestedGroupCandidates(
                    $group,
                ),
            ],
        );
    }

    #[Route(
        path: '/groups/{group}/members',
        name: 'admin/scim-sync/groups/member-add',
        requirements: [
            'group' => '\d+',
        ],
        methods: ['POST'],
    )]
    public function addMember(
        Request $request,
        Group $group,
    ): Response {
        $this->denyAccessUnlessGranted(
            ScimGroupVoter::MANAGE,
            $group,
        );
        $this->assertCustom($group);
        $this->denyAccessUnlessGranted(SudoVoter::ATTRIBUTE);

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
            'admin/scim-sync/groups/edit',
            [
                'group' => $group->id,
            ],
        );
    }

    #[Route(
        path: '/groups/{group}/members/{lidnr}/remove',
        name: 'admin/scim-sync/groups/member-remove',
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
    ): Response {
        $this->denyAccessUnlessGranted(
            ScimGroupVoter::MANAGE,
            $group,
        );
        $this->assertCustom($group);
        $this->denyAccessUnlessGranted(SudoVoter::ATTRIBUTE);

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
            'admin/scim-sync/groups/edit',
            [
                'group' => $group->id,
            ],
        );
    }

    #[Route(
        path: '/groups/{group}/delete',
        name: 'admin/scim-sync/groups/delete',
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
    public function delete(Group $group): Response
    {
        $this->denyAccessUnlessGranted(
            ScimGroupVoter::MANAGE,
            $group,
        );
        $this->assertCustom($group);
        $this->denyAccessUnlessGranted(SudoVoter::ATTRIBUTE);

        $body = $group->body;

        // Deleting the group also deletes its membership rows. The object on the source is
        // left in place: the nightly reconciliation reports it as an orphan rather than
        // deleting it.
        $this->entityManager->remove($group);
        $this->entityManager->flush();

        $this->addFlash(
            AlertTypes::Success->value,
            $this->translator->trans(
                'The group has been deleted; the SCIM source keeps its object, '
                . 'and the reconciliation reports it.',
            ),
        );

        return null !== $body
            ? $this->redirectToRoute(
                'admin/scim-sync/groups/body',
                [
                    'body' => $body->id,
                ],
            )
            : $this->redirectToRoute('admin/scim-sync/groups');
    }

    #[Route(
        path: '/groups/{group}/nested',
        name: 'admin/scim-sync/groups/nested-add',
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
        $this->assertCustom($group);
        $this->denyAccessUnlessGranted(SudoVoter::ATTRIBUTE);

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
                ? $this->groupResolver->groupFor(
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
            'admin/scim-sync/groups/edit',
            [
                'group' => $group->id,
            ],
        );
    }

    #[Route(
        path: '/groups/{group}/nested/{child}/remove',
        name: 'admin/scim-sync/groups/nested-remove',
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
        $this->assertCustom($group);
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
            'admin/scim-sync/groups/edit',
            [
                'group' => $group->id,
            ],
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
                displayName: $resolved->displayName,
                memberCount: count($resolved->memberLidnrs),
                scimSyncedAt: ($rows[$sourceKey] ?? null)?->scimSyncedAt,
            );
        }

        return $groups;
    }

    private function assertCustom(Group $group): void
    {
        if ($group->derived) {
            throw $this->createAccessDeniedException(
                'Groups derived from the register cannot be edited.',
            );
        }
    }

    /**
     * The groups the contained-groups select offers: every group the sync produces, the rows that
     * exist and the derived groups the resolver knows, sorted by display name. The group itself
     * and the groups it already contains are left out.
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

            $resolved = $this->groupResolver->resolve($sourceKey);
            $candidates[$sourceKey] = $resolved->displayName ?? $sourceKey;
        }

        unset($candidates[(string) $group->sourceKey]);
        foreach ($group->getMemberships() as $membership) {
            unset($candidates[(string) $membership->childGroup?->sourceKey]);
        }

        uasort(
            $candidates,
            static fn (string $a, string $b): int => $a <=> $b,
        );

        $options = [];
        foreach ($candidates as $sourceKey => $displayName) {
            $options[] = [
                'sourceKey' => $sourceKey,
                'displayName' => $displayName,
            ];
        }

        return $options;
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
