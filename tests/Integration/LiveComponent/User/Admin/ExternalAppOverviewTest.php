<?php

declare(strict_types=1);

namespace App\Tests\Integration\LiveComponent\User\Admin;

use App\Entity\User\ExternalApp;
use App\Repository\User\ExternalAppRepository;
use App\Tests\Integration\DatabaseTestCase;
use App\Twig\Components\User\Admin\ExternalAppOverview;

final class ExternalAppOverviewTest extends DatabaseTestCase
{
    public function testAPageBeyondTheLastOneIsClampedByTheOverview(): void
    {
        self::assertNotEmpty(
            $this->entityManager->getRepository(ExternalApp::class)->findAll(),
        );

        $overview = new ExternalAppOverview(
            self::getContainer()->get(ExternalAppRepository::class),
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
