<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service\Career;

use App\Entity\Career\Company;
use App\Entity\Career\Enums\CompanyAuditVerbs;
use App\Entity\User\User;
use App\Repository\Career\CompanyAuditLogRepository;
use App\Repository\Career\CompanyRepository;
use App\Service\Career\CompanyAuditLogger;
use App\Tests\Integration\DatabaseTestCase;

final class CompanyAuditLoggerTest extends DatabaseTestCase
{
    public function testAnEntryComesBackNewestFirstWithItsActorAndDetail(): void
    {
        $company = $this->company();
        $logger = $this->logger();
        $actor = $this->boardMember();

        $logger->log(
            $company,
            null,
            CompanyAuditVerbs::CompanyCreated,
        );
        $logger->log(
            $company,
            $actor,
            CompanyAuditVerbs::PackageCreated,
            'a package sold to the company',
        );
        $this->entityManager->flush();

        $entries = $this->repository()->findRecentForCompany($company);

        self::assertCount(
            2,
            $entries,
        );
        self::assertSame(
            CompanyAuditVerbs::PackageCreated,
            $entries[0]->verb,
        );
        self::assertSame(
            $actor->getDisplayName(),
            $entries[0]->getActorDisplayName(),
        );
        self::assertSame(
            'a package sold to the company',
            $entries[0]->detail,
        );
        self::assertSame(
            CompanyAuditVerbs::CompanyCreated,
            $entries[1]->verb,
        );
        self::assertSame(
            '',
            $entries[1]->detail,
        );
    }

    public function testAnotherCompanysTimelineIsNotMixedIn(): void
    {
        $this->logger()->log(
            $this->company('orbit-analytics'),
            null,
            CompanyAuditVerbs::CompanyCreated,
        );
        $this->entityManager->flush();

        self::assertSame(
            [],
            $this->repository()->findRecentForCompany($this->company()),
        );
    }

    private function company(string $slug = 'nexunt'): Company
    {
        $company = self::getContainer()->get(CompanyRepository::class)->findOneBy(['slugName' => $slug]);
        self::assertInstanceOf(
            Company::class,
            $company,
        );

        return $company;
    }

    private function boardMember(): User
    {
        $user = $this->entityManager->getRepository(User::class)->find(8025);
        self::assertInstanceOf(
            User::class,
            $user,
        );

        return $user;
    }

    private function logger(): CompanyAuditLogger
    {
        return new CompanyAuditLogger($this->entityManager);
    }

    private function repository(): CompanyAuditLogRepository
    {
        return self::getContainer()->get(CompanyAuditLogRepository::class);
    }
}
