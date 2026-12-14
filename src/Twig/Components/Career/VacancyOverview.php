<?php

declare(strict_types=1);

namespace App\Twig\Components\Career;

use App\Entity\Career\Company;
use App\Entity\Career\Enums\VacancyCategories;
use App\Entity\Career\Vacancy;
use App\Repository\Application\LabelRepositoryInterface;
use App\Repository\Career\CompanyRepository;
use App\Repository\Career\VacancyLabelRepository;
use App\Repository\Career\VacancyRepository;
use App\Twig\Components\Application\AbstractInfiniteScrollOverview;
use App\Twig\Components\Application\FiltersLabelsTrait;
use App\Twig\Components\Application\SeededShuffleTrait;
use Override;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\Metadata\UrlMapping;

use function array_intersect;
use function array_slice;
use function array_values;
use function count;

/**
 * Backs the public vacancies overview: the whole filter set (category, owning company, labels and a free-text search)
 * is defined here and is mirrored into the query string, so the address bar is a shareable, reload-safe link. A company
 * card's per-category link lands here with `?category=...&company=...` pre-applied. Infinite scroll grows `limit`
 * through the loadMore action.
 *
 * As on the company overview, the vacancies are listed in a random order, so that a company is not structurally
 * favoured by where its name falls in the alphabet. The order is drawn once, at mount, and kept as a seed for as long
 * as the visitor stays on the page; without that, every filter keystroke and every loaded page would reshuffle the list
 * under the reader. Reloading the page draws a new order.
 */
#[AsLiveComponent(
    name: 'Career:VacancyOverview',
    template: 'components/Career/VacancyOverview.html.twig',
)]
final class VacancyOverview extends AbstractInfiniteScrollOverview
{
    use FiltersLabelsTrait;
    use SeededShuffleTrait;

    #[LiveProp(
        writable: true,
        url: true,
    )]
    public ?string $category = null;

    #[LiveProp(
        writable: true,
        url: new UrlMapping(as: 'company'),
    )]
    public ?string $companyFilter = null;

    #[LiveProp(
        writable: true,
        url: true,
    )]
    public string $search = '';

    /** @var int[] */
    #[LiveProp(
        writable: true,
        url: new UrlMapping(as: 'labels'),
    )]
    public array $labelFilters = [];

    /** @var int[]|null */
    private ?array $ids = null;

    /** @var int[]|null */
    private ?array $highlights = null;

    /** @var Vacancy[]|null */
    private ?array $vacancies = null;

    /** @var Vacancy[]|null */
    private ?array $highlighted = null;

    public function __construct(
        private readonly VacancyRepository $vacancyRepository,
        private readonly VacancyLabelRepository $vacancyLabelRepository,
        private readonly CompanyRepository $companyRepository,
        private readonly RequestStack $requestStack,
    ) {
    }

    public function mount(): void
    {
        $this->drawSeed();
        $this->labelFilters = $this->labelsFromQuery();
    }

    /**
     * @return Vacancy[]
     */
    public function getVacancies(): array
    {
        return $this->vacancies ??= $this->vacancyRepository->findForOverviewByIds(
            array_slice(
                $this->shuffledIds(),
                0,
                $this->limit,
            ),
        );
    }

    /**
     * The highlighted vacancies among the current results, for the strip above the grid. Narrowed by the filters, so
     * filtering down to internships does not leave a highlighted full-time job at the top.
     *
     * @return Vacancy[]
     */
    public function getHighlightedVacancies(): array
    {
        return $this->highlighted ??= $this->vacancyRepository->findForOverviewByIds(
            array_values(
                array_intersect(
                    $this->shuffledIds(),
                    $this->highlightedIds(),
                ),
            ),
        );
    }

    /**
     * @return int[]
     */
    public function getHighlightedIds(): array
    {
        return $this->highlightedIds();
    }

    public function getTotalCount(): int
    {
        return count($this->matchingIds());
    }

    #[Override]
    public function hasMore(): bool
    {
        return $this->getTotalCount() > count($this->getVacancies());
    }

    /**
     * @return VacancyCategories[]
     */
    public function getCategories(): array
    {
        return VacancyCategories::cases();
    }

    /**
     * @return Company[]
     */
    public function getCompanies(): array
    {
        return $this->companyRepository->findAllPublic();
    }

    #[Override]
    protected function labelRepository(): LabelRepositoryInterface
    {
        return $this->vacancyLabelRepository;
    }

    /**
     * The matching vacancies in this visitor's order.
     *
     * @return int[]
     */
    private function shuffledIds(): array
    {
        return $this->shuffleIds($this->matchingIds());
    }

    /**
     * @return int[]
     */
    private function highlightedIds(): array
    {
        return $this->highlights ??= $this->vacancyRepository->findHighlightedIds();
    }

    /**
     * @return int[]
     */
    private function matchingIds(): array
    {
        return $this->ids ??= $this->vacancyRepository->findActiveIdsForOverview(
            category: null !== $this->category
                ? VacancyCategories::tryFrom($this->category)
                : null,
            companySlugName: '' !== (string) $this->companyFilter
                ? $this->companyFilter
                : null,
            labelIds: self::positiveIntIds($this->labelFilters),
            search: $this->search,
        );
    }
}
