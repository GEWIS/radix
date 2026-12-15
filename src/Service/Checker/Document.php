<?php

declare(strict_types=1);

namespace App\Service\Checker;

use App\Entity\Register\Meeting as MeetingModel;
use App\Entity\Register\SubDecision\BodyRegulation as BodyRegulationModel;
use App\Entity\Register\SubDecision\Financial\Budget as BudgetModel;
use App\Repository\Checker\DocumentRepository;

class Document
{
    public function __construct(private readonly DocumentRepository $documentRepository)
    {
    }

    /**
     * @return array<array-key, BudgetModel>
     */
    public function getBudgetsDuringMeeting(MeetingModel $meeting): array
    {
        return $this->documentRepository->findBudgetsDuringMeeting($meeting);
    }

    /**
     * @return array<array-key, BodyRegulationModel>
     */
    public function getBodyRegulationsDuringMeeting(MeetingModel $meeting): array
    {
        return $this->documentRepository->findBodyRegulationsDuringMeeting($meeting);
    }
}
