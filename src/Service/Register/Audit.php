<?php

declare(strict_types=1);

namespace App\Service\Register;

use App\Entity\Register\AuditEntry as AuditEntryModel;
use App\Repository\Register\AuditEntryRepository;

class Audit
{
    public function __construct(private readonly AuditEntryRepository $auditEntryRepository)
    {
    }

    public function persist(AuditEntryModel $entry): void
    {
        $this->auditEntryRepository->persist($entry);
    }
}
