<?php

declare(strict_types=1);

namespace App\Service\Career;

use App\Entity\Career\Vacancy;
use App\Entity\Career\VacancyRevision;
use App\Form\Career\VacancyProfile\VacancyData;
use App\Repository\Career\CompanyJobPackageRepository;
use App\Repository\Career\VacancyLabelRepository;

use function array_filter;
use function array_map;

/**
 * Writes the vacancy form's fields onto the vacancy and its working revision. The package and the labels are
 * identifiers in the form data, so resolving them to records requires the repositories.
 */
class VacancyFormMapper
{
    public function __construct(
        private readonly CompanyJobPackageRepository $packageRepository,
        private readonly VacancyLabelRepository $vacancyLabelRepository,
    ) {
    }

    public function apply(
        VacancyData $data,
        Vacancy $vacancy,
        VacancyRevision $revision,
    ): void {
        $vacancy->slugName = (string) $data->slugName;

        $package = null !== $data->packageId
            ? $this->packageRepository->find($data->packageId)
            : null;

        if (null !== $package) {
            $vacancy->package = $package;
        }

        $vacancy->published = $data->published;

        if (null !== $data->category) {
            $revision->category = $data->category;
        }

        $revision->startDate = $data->startDate;
        $revision->endDate = $data->endDate;

        $data->applyTexts($revision);

        $revision->contactName = $data->contactName;
        $revision->contactEmail = $data->contactEmail;
        $revision->contactPhone = $data->contactPhone;

        $this->applyLabels(
            $data,
            $revision,
        );
    }

    private function applyLabels(
        VacancyData $data,
        VacancyRevision $revision,
    ): void {
        $wanted = array_filter(array_map(
            $this->vacancyLabelRepository->find(...),
            $data->labelIds,
        ));

        $revision->removeLabels($revision->getLabels()->toArray());
        $revision->addLabels($wanted);
    }
}
