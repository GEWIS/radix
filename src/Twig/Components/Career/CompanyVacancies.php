<?php

declare(strict_types=1);

namespace App\Twig\Components\Career;

use App\Entity\Career\Vacancy;
use App\Repository\Career\VacancyRepository;
use App\Twig\Components\Application\SeededShuffleTrait;
use App\Twig\Components\Concerns\PanelPagerTrait;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\DefaultActionTrait;

use function count;

/**
 * One vacancy at a time on the company page, paged with Application:PanelPager.
 */
#[AsLiveComponent(
    name: 'Career:Company:Vacancies',
    template: 'components/Career/CompanyVacancies.html.twig',
)]
class CompanyVacancies
{
    use DefaultActionTrait;
    use PanelPagerTrait;
    use SeededShuffleTrait;

    #[LiveProp]
    public string $companySlug;

    public function __construct(
        private readonly VacancyRepository $vacancyRepository,
    ) {
    }

    public function mount(): void
    {
        $this->drawSeed();
    }

    /**
     * All active vacancies for this company, across all categories.
     *
     * @return Vacancy[]
     */
    public function vacancies(): array
    {
        $ids = $this->vacancyRepository->findActiveIdsForOverview(
            companySlugName: $this->companySlug,
        );

        $ids = $this->shuffleIds($ids);

        return $this->vacancyRepository->findForOverviewByIds($ids);
    }

    protected function pagedItemCount(): int
    {
        return count($this->vacancies());
    }

    public function currentVacancy(): ?Vacancy
    {
        $vacancies = $this->vacancies();

        if ([] === $vacancies) {
            return null;
        }

        return $vacancies[$this->index % count($vacancies)];
    }
}
