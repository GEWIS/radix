<?php

declare(strict_types=1);

namespace App\Twig\Components\Association\Admin;

use App\Entity\Association\Body;
use App\Entity\User\Enums\UserRoles;
use App\Entity\User\User;
use App\Repository\Association\BodyRepository;
use App\Twig\Components\Application\AbstractPaginatedOverview;
use App\ViewModel\Application\ResultPage;
use App\ViewModel\Association\BodyPageRow;
use Override;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;

use function array_slice;
use function array_values;
use function count;
use function ksort;

/**
 * The bodies whose page a reader may write, or, for a user who administers the register, every body the association has
 * ever had. That last list is the one worth paging: it grows with the association's history and never shrinks.
 *
 * The window is taken in PHP rather than in the query. Two of the three lists this pages over are not queries at all,
 * one being the reader's own installations read from their member, and a body count in the hundreds is not worth three
 * fetching strategies to slice at the database.
 *
 * @extends AbstractPaginatedOverview<BodyPageRow>
 */
#[AsLiveComponent(
    name: 'Association:Admin:BodyPageOverview',
    template: 'components/Association/Admin/BodyPageOverview.html.twig',
)]
#[IsGranted(
    attribute: new Expression(
        'is_granted("' . UserRoles::ActiveMember->value . '") or is_granted("' . UserRoles::Board->value . '")',
    ),
    message: 'You are not allowed to administer bodies.',
)]
final class BodyPageOverview extends AbstractPaginatedOverview
{
    public function __construct(
        private readonly BodyRepository $bodyRepository,
        private readonly Security $security,
    ) {
    }

    /**
     * @return list<BodyPageRow>
     */
    public function getBodies(): array
    {
        return $this->getRows();
    }

    /**
     * @return ResultPage<BodyPageRow>
     */
    #[Override]
    protected function fetchPage(
        int $page,
        int $pageSize,
    ): ResultPage {
        $bodies = $this->listableBodies();
        $window = array_slice(
            $bodies,
            ($page - 1) * $pageSize,
            $pageSize,
        );

        // Only the page being shown is warmed; the rest would be a query per body that is not on screen.
        $this->bodyRepository->warmPageAssociations($window);

        return new ResultPage(
            BodyPageRow::fromBodies($window),
            count($bodies),
        );
    }

    /**
     * @return list<Body>
     */
    private function listableBodies(): array
    {
        // A user who administers the register reads this page as the list of bodies rather than as the list of pages
        // they may write, and that list includes the ones that have been abrogated.
        if ($this->security->isGranted(UserRoles::RegisterReadOnly->value)) {
            return array_values($this->bodyRepository->findAll());
        }

        if ($this->security->isGranted(UserRoles::Board->value)) {
            return array_values($this->bodyRepository->findActive());
        }

        $user = $this->security->getUser();
        if (!$user instanceof User) {
            return [];
        }

        $bodies = [];
        foreach ($user->member->getCurrentBodyInstallations() as $installation) {
            $bodies[$installation->body->abbr] = $installation->body;
        }

        ksort($bodies);

        return array_values($bodies);
    }
}
