<?php

declare(strict_types=1);

namespace App\Twig\Components\User\Admin;

use App\Entity\User\Enums\UserRoles;
use App\Entity\User\Group;
use App\Entity\User\GroupMembership;
use App\Form\Register\MemberLookupType;
use App\Repository\User\GroupRepository;
use App\Security\User\ScimGroupVoter;
use App\Security\User\SudoVoter;
use App\Twig\Components\Application\AbstractPaginatedOverview;
use App\ViewModel\Application\ResultPage;
use Closure;
use Override;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormView;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveProp;

/**
 * The members and, for an association-wide custom group, the nested groups of a custom group, both
 * paged through the live component. The row actions and the add forms still submit to the group
 * controller and reload the page.
 *
 * A live request is independent of the edit page's gates, so the component re-checks the group
 * permission and the sudo grant on every page it fetches.
 *
 * @extends AbstractPaginatedOverview<GroupMembership>
 */
#[AsLiveComponent(
    name: 'User:Admin:ScimGroupContentsOverview',
    template: 'components/User/Admin/ScimGroupContentsOverview.html.twig',
)]
#[IsGranted(UserRoles::ActiveMember->value)]
final class ScimGroupContentsOverview extends AbstractPaginatedOverview
{
    public const string NESTED = 'nested';

    #[LiveProp]
    public Group $group;

    private ?FormView $memberForm = null;

    public function __construct(
        private readonly GroupRepository $groupRepository,
        private readonly FormFactoryInterface $formFactory,
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly Security $security,
    ) {
    }

    public function getMemberForm(): FormView
    {
        $this->ensureAccess();

        if (null === $this->memberForm) {
            $this->memberForm = $this->formFactory->create(
                MemberLookupType::class,
                null,
                [
                    'action' => $this->urlGenerator->generate(
                        $this->groupPrefix() . '/member-add',
                        $this->groupParams(),
                    ),
                ],
            )->createView();
        }

        return $this->memberForm;
    }

    /**
     * @return list<GroupMembership>
     */
    public function getContainedRows(): array
    {
        return $this->getRows(self::NESTED);
    }

    /**
     * @return list<mixed>
     */
    #[Override]
    protected function filterKey(): array
    {
        return [$this->group->id];
    }

    /**
     * @return ResultPage<GroupMembership>
     */
    #[Override]
    protected function fetchPage(
        int $page,
        int $pageSize,
    ): ResultPage {
        $this->ensureAccess();

        $members = $this->groupRepository->paginateMembers(
            $this->group,
            $page,
            $pageSize,
        );

        return new ResultPage(
            $members['items'],
            $members['total'],
        );
    }

    /**
     * @return array<string, Closure(int, int): ResultPage<GroupMembership>>
     */
    #[Override]
    protected function otherTables(): array
    {
        return [
            self::NESTED => fn (
                int $page,
                int $pageSize,
            ): ResultPage => $this->fetchNested(
                $page,
                $pageSize,
            ),
        ];
    }

    /**
     * @return ResultPage<GroupMembership>
     */
    private function fetchNested(
        int $page,
        int $pageSize,
    ): ResultPage {
        $this->ensureAccess();

        if (null !== $this->group->body) {
            return new ResultPage(
                [],
                0,
            );
        }

        $contained = $this->groupRepository->paginateContainedGroups(
            $this->group,
            $page,
            $pageSize,
        );

        return new ResultPage(
            $contained['items'],
            $contained['total'],
        );
    }

    private function ensureAccess(): void
    {
        if (
            !$this->security->isGranted(
                ScimGroupVoter::MANAGE,
                $this->group,
            )
            || !$this->security->isGranted(SudoVoter::ATTRIBUTE)
        ) {
            throw new AccessDeniedException();
        }
    }

    private function groupPrefix(): string
    {
        return null !== $this->group->body
            ? 'admin/bodies/groups'
            : 'admin/groups';
    }

    /**
     * @return array{body?: int|null, group: int|null}
     */
    private function groupParams(): array
    {
        $params = [
            'group' => $this->group->id,
        ];
        if (null !== $this->group->body) {
            $params['body'] = $this->group->body->id;
        }

        return $params;
    }
}
