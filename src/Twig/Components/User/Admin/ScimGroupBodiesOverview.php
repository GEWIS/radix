<?php

declare(strict_types=1);

namespace App\Twig\Components\User\Admin;

use App\Entity\Association\Body;
use App\Entity\User\Enums\UserRoles;
use App\Entity\User\User;
use App\Repository\Association\BodyRepository;
use App\Repository\User\GroupRepository;
use App\Security\User\ScimGroupVoter;
use App\Security\User\SudoVoter;
use App\Twig\Components\Application\AbstractPaginatedOverview;
use App\ViewModel\Application\ResultPage;
use App\ViewModel\Scim\ScimBodyListRow;
use Override;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveProp;

use function array_map;
use function array_unique;
use function array_values;
use function iterator_to_array;

/**
 * The active bodies on the groups administration's bodies list: for the board and administrators
 * every active body, for everyone else only the bodies they are installed in. The custom group
 * count is the number of custom groups of the body, never the derived groups.
 *
 * @extends AbstractPaginatedOverview<ScimBodyListRow>
 */
#[AsLiveComponent(
    name: 'User:Admin:ScimGroupBodiesOverview',
    template: 'components/User/Admin/ScimGroupBodiesOverview.html.twig',
)]
#[IsGranted(ScimGroupVoter::VIEW)]
#[IsGranted(SudoVoter::ATTRIBUTE)]
final class ScimGroupBodiesOverview extends AbstractPaginatedOverview
{
    #[LiveProp(
        writable: true,
        url: true,
    )]
    public string $search = '';

    public function __construct(
        private readonly BodyRepository $bodyRepository,
        private readonly GroupRepository $groupRepository,
        private readonly Security $security,
    ) {
    }

    /**
     * @return list<ScimBodyListRow>
     */
    public function getBodies(): array
    {
        return $this->getRows();
    }

    /**
     * @return list<mixed>
     */
    #[Override]
    protected function filterKey(): array
    {
        return [
            $this->search,
        ];
    }

    /**
     * @return ResultPage<ScimBodyListRow>
     */
    #[Override]
    protected function fetchPage(
        int $page,
        int $pageSize,
    ): ResultPage {
        $paginator = $this->bodyRepository->paginateBodies(
            null,
            false,
            $page,
            $pageSize,
            $this->search,
            $this->visibleBodyIds(),
        );
        $bodies = iterator_to_array(
            $paginator->getIterator(),
            false,
        );
        $counts = $this->groupRepository->countCustomByBodyIds(
            array_map(
                static fn (Body $body): int => (int) $body->id,
                $bodies,
            ),
        );

        return new ResultPage(
            array_map(
                static fn (Body $body): ScimBodyListRow => new ScimBodyListRow(
                    $body,
                    $counts[(int) $body->id] ?? 0,
                ),
                $bodies,
            ),
            $paginator->count(),
        );
    }

    /**
     * @return list<int>|null null when the user may view every active body
     */
    private function visibleBodyIds(): ?array
    {
        if ($this->security->isGranted(UserRoles::Board->value)) {
            return null;
        }

        $user = $this->security->getUser();
        if (!$user instanceof User) {
            return [];
        }

        $ids = [];
        foreach ($user->member->getCurrentBodyInstallations() as $installation) {
            $ids[] = (int) $installation->body->id;
        }

        return array_values(array_unique($ids));
    }
}
