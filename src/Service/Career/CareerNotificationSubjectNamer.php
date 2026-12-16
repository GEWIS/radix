<?php

declare(strict_types=1);

namespace App\Service\Career;

use App\Entity\Application\Enums\NotificationType;
use App\Repository\Career\CompanyRevisionRepository;
use App\Repository\Career\VacancyRevisionRepository;
use App\Service\Application\AbstractNotificationSubjectNamer;
use Override;

/**
 * A vacancy under review is named by its own title; a company profile has no name of its own, so it is named by the
 * company that put it forward.
 */
final class CareerNotificationSubjectNamer extends AbstractNotificationSubjectNamer
{
    public function __construct(
        private readonly CompanyRevisionRepository $companyRevisionRepository,
        private readonly VacancyRevisionRepository $vacancyRevisionRepository,
    ) {
    }

    #[Override]
    public function supports(NotificationType $type): bool
    {
        return NotificationType::CompanyRevisionAwaitingReview === $type
            || NotificationType::VacancyRevisionAwaitingReview === $type;
    }

    /**
     * @inheritDoc
     */
    #[Override]
    public function namesFor(
        NotificationType $type,
        array $subjectIds,
    ): array {
        $names = [];

        if (NotificationType::VacancyRevisionAwaitingReview === $type) {
            foreach ($this->vacancyRevisionRepository->findBy(['id' => $subjectIds]) as $revision) {
                $id = $revision->id;
                if (null === $id) {
                    continue;
                }

                $names[$id] = $this->localised($revision->name);
            }

            return $names;
        }

        $subjects = $this->companyRevisionRepository->findBy(['id' => $subjectIds]);

        foreach ($subjects as $subject) {
            $id = $subject->id;
            if (null === $id) {
                continue;
            }

            $names[$id] = $this->plain($subject->company->name);
        }

        return $names;
    }
}
