<?php

declare(strict_types=1);

namespace App\Tests\Entity\Career\Enums;

use App\Entity\Career\Enums\CompanyAuditVerbs;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Translation\IdentityTranslator;

final class CompanyAuditVerbsTest extends TestCase
{
    public function testEveryVerbReadsAsASentenceAboutWhoDidWhat(): void
    {
        $translator = new IdentityTranslator();

        foreach (CompanyAuditVerbs::cases() as $verb) {
            self::assertNotSame(
                '',
                $verb->message(
                    'Ada Lovelace',
                    'job',
                )->trans($translator),
            );
        }
    }

    public function testTheActorAndWhatTheyActedOnAreBothFilledIn(): void
    {
        self::assertSame(
            'Ada Lovelace added the job package',
            CompanyAuditVerbs::PackageCreated->message(
                'Ada Lovelace',
                'job',
            )->trans(new IdentityTranslator()),
        );
    }
}
