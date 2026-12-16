<?php

declare(strict_types=1);

namespace App\Tests\Entity\User;

use App\Entity\Association\Member;
use App\Entity\User\PasswordReset;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(PasswordReset::class)]
final class PasswordResetTest extends TestCase
{
    /**
     * A reset names the member whose password it may change.
     */
    public function testAResetNamesItsMember(): void
    {
        $reset = new PasswordReset(
            new DateTimeImmutable('+1 hour'),
            'selector',
            'hash',
            $this->member(),
        );

        self::assertSame(
            8100,
            $reset->member?->lidnr,
        );
    }

    private function member(): Member
    {
        $member = new Member();
        $member->lidnr = 8100;
        $member->initials = 'T.';
        $member->firstName = 'Test';
        $member->middleName = '';
        $member->lastName = 'Lid';

        return $member;
    }
}
