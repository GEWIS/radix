<?php

declare(strict_types=1);

namespace App\Tests\Integration\LiveComponent\Association;

use App\Entity\Association\Authorization;
use App\Repository\Association\AuthorizationRepository;
use App\Tests\Integration\DatabaseTestCase;
use App\Twig\Components\Association\AuthorizationOverview;

final class AuthorizationOverviewTest extends DatabaseTestCase
{
    public function testAPageBeyondTheLastOneIsClampedByTheOverview(): void
    {
        $authorization = $this->entityManager->getRepository(Authorization::class)->findOneBy([]);
        self::assertInstanceOf(
            Authorization::class,
            $authorization,
        );

        $overview = new AuthorizationOverview(
            self::getContainer()->get(AuthorizationRepository::class),
        );
        $overview->number = $authorization->meetingNumber;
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
