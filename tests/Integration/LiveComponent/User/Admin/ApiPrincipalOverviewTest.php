<?php

declare(strict_types=1);

namespace App\Tests\Integration\LiveComponent\User\Admin;

use App\Entity\User\ApiPrincipal;
use App\Service\User\ApiPrincipalService;
use App\Tests\Integration\DatabaseTestCase;
use App\Twig\Components\User\Admin\ApiPrincipalOverview;

final class ApiPrincipalOverviewTest extends DatabaseTestCase
{
    public function testAPageBeyondTheLastOneIsClampedByTheOverview(): void
    {
        self::assertNotEmpty(
            $this->entityManager->getRepository(ApiPrincipal::class)->findAll(),
        );

        $overview = new ApiPrincipalOverview(
            self::getContainer()->get(ApiPrincipalService::class),
        );
        $overview->page = 999;

        self::assertNotEmpty($overview->getRows());
        self::assertSame(
            $overview->getTotalPages(),
            $overview->page,
        );
        self::assertSame(
            1,
            $overview->page,
        );
    }
}
