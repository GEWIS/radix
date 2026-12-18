<?php

declare(strict_types=1);

namespace App\Controller\User;

use App\Entity\Application\Enums\AlertTypes;
use App\Entity\Association\Body;
use App\Entity\User\Enums\UserRoles;
use App\Entity\User\Group;
use App\Entity\User\GroupPermission;
use App\Form\User\ScimCustomGroupType;
use App\Message\Scim\SyncGroupMessage;
use App\Repository\Association\BodyRepository;
use App\Repository\User\GroupPermissionRepository;
use App\Security\User\SudoVoter;
use App\Service\Scim\ScimGroupKey;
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

use function ceil;
use function in_array;
use function iterator_to_array;
use function max;

/**
 * The administration's groups pages: the association-wide custom groups, the ones linked to no body
 * and the replacement for the directories' groups, and the page of the bodies the administration
 * allowed to have them. The keyholders of an allowed body manage those groups under
 * ROLE_GROUP_ADMIN and the administrators manage them as well; deciding which bodies are allowed is
 * the administrators' alone, on its own page. Every write is behind a sudo grant.
 */
#[IsGranted(UserRoles::GroupAdmin->value)]
#[Route(path: '/admin/groups')]
class AdminGroupsController extends AbstractController
{
    public function __construct(
        private readonly BodyRepository $bodyRepository,
        private readonly GroupPermissionRepository $groupPermissionRepository,
        private readonly MessageBusInterface $messageBus,
        #[Autowire(service: 'doctrine.orm.application_entity_manager')]
        private readonly EntityManagerInterface $entityManager,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: '',
        name: 'admin/groups',
        methods: ['GET'],
    )]
    public function index(): Response
    {
        $form = null;
        if ($this->isGranted(SudoVoter::ATTRIBUTE)) {
            $form = $this->createForm(
                ScimCustomGroupType::class,
                new Group(
                    displayName: '',
                    derived: false,
                ),
            );
        }

        return $this->render(
            'user/admin/groups.html.twig',
            [
                'form' => $form,
            ],
        );
    }

    /**
     * The bodies the administration allowed to manage association-wide groups, paginated: the
     * chair and the secretary of a body allowed here manage those groups, and the keyholders of
     * every other body manage only that body's groups.
     */
    #[Route(
        path: '/permissions',
        name: 'admin/groups/permissions',
        methods: ['GET'],
    )]
    public function permissions(
        #[MapQueryParameter]
        int $page = 1,
        #[MapQueryParameter]
        int $pageSize = 10,
    ): Response {
        $this->denyAccessUnlessGranted(UserRoles::Admin->value);

        if (
            !in_array(
                $pageSize,
                [
                    10,
                    25,
                    50,
                    100,
                ],
                true,
            )
        ) {
            $pageSize = 10;
        }

        $page = max(
            1,
            $page,
        );

        $paginator = $this->bodyRepository->paginateBodies(
            null,
            true,
            $page,
            $pageSize,
        );

        $total = $paginator->count();

        return $this->render(
            'user/admin/group-permissions.html.twig',
            [
                'bodies' => iterator_to_array(
                    $paginator->getIterator(),
                ),
                'allowedBodyIds' => $this->groupPermissionRepository->findAllowedBodyIds(),
                'currentPage' => $page,
                'pageSize' => $pageSize,
                'totalPages' => max(
                    1,
                    (int) ceil(
                        $total / $pageSize,
                    ),
                ),
                'totalCount' => $total,
            ],
        );
    }

    #[Route(
        path: '/create',
        name: 'admin/groups/create',
        methods: ['POST'],
    )]
    public function create(Request $request): Response
    {
        $this->denyAccessUnlessGranted(SudoVoter::ATTRIBUTE);

        $group = new Group(
            displayName: '',
            derived: false,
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
            $this->entityManager->persist($group);
            $this->entityManager->flush();

            // The group's key is its own id under the sync's scheme, and only known once the row
            // has an id.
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

            return $this->redirectToRoute('admin/groups');
        }

        $this->addFlash(
            AlertTypes::Danger->value,
            $this->translator->trans('The group could not be created.'),
        );

        return $this->redirectToRoute('admin/groups');
    }

    #[IsCsrfTokenValid(
        id: new Expression(
            '"scim_group_permission-" ~ args["body"].id',
        ),
        tokenKey: '_csrf_token',
    )]
    #[Route(
        path: '/permissions/{body}',
        name: 'admin/groups/permission',
        requirements: [
            'body' => '\d+',
        ],
        methods: ['POST'],
    )]
    public function togglePermission(Body $body): Response
    {
        $this->denyAccessUnlessGranted(UserRoles::Admin->value);
        $this->denyAccessUnlessGranted(SudoVoter::ATTRIBUTE);

        $permission = $this->groupPermissionRepository->findByOrganId(
            (int) $body->id,
        );
        if (null !== $permission) {
            $this->entityManager->remove($permission);
        } else {
            $this->entityManager->persist(new GroupPermission($body));
        }

        $this->entityManager->flush();

        $this->addFlash(
            AlertTypes::Success->value,
            $this->translator->trans(
                null !== $permission
                    ? 'The body may no longer manage association-wide groups.'
                    : 'The body may manage association-wide groups.',
            ),
        );

        return $this->redirectToRoute('admin/groups/permissions');
    }
}
