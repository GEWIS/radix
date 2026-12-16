<?php

declare(strict_types=1);

namespace App\Tests\Entity\Career;

use App\Entity\Career\CompanyAuditLog;
use App\Entity\User\User;
use PHPUnit\Framework\TestCase;

final class CompanyAuditLogTest extends TestCase
{
    public function testAnEntryNobodyIsBehindShowsNoActorName(): void
    {
        $entry = new CompanyAuditLog();

        self::assertNull($entry->getActorDisplayName());
    }

    public function testTheActorNameComesFromTheActor(): void
    {
        $actor = self::createStub(User::class);
        $actor->method('getDisplayName')->willReturn('Ilse Vermeer');

        $entry = new CompanyAuditLog();
        $entry->actor = $actor;

        self::assertSame(
            'Ilse Vermeer',
            $entry->getActorDisplayName(),
        );
    }
}
