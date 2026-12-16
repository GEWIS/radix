<?php

declare(strict_types=1);

namespace App\Tests\Entity\Application;

use App\Entity\Activity\ActivityRevision;
use App\Entity\Association\Member;
use App\Entity\User\User;
use PHPUnit\Framework\TestCase;

/**
 * AbstractRevision's shared workflow fields, exercised through the concrete ActivityRevision: the display helpers
 * name the member who authored the revision and the account that last edited it, and fall back to '' and null
 * respectively when neither has been set.
 */
final class AbstractRevisionInvariantsTest extends TestCase
{
    public function testAFreshRevisionHasNoAuthorOrLastEditorName(): void
    {
        $revision = new ActivityRevision();

        self::assertSame(
            '',
            $revision->getAuthorDisplayName(),
        );
        self::assertNull($revision->getLastEditorDisplayName());
    }

    public function testAuthorDisplayNameComesFromTheMember(): void
    {
        $member = self::createStub(Member::class);
        $member->method('getFullName')->willReturn('Jane Member');

        $revision = new ActivityRevision();
        $revision->setAuthor($member);

        self::assertSame(
            'Jane Member',
            $revision->getAuthorDisplayName(),
        );
    }

    public function testLastEditorDisplayNameComesFromTheAccount(): void
    {
        $user = self::createStub(User::class);
        $user->method('getDisplayName')->willReturn('Jane Account');

        $revision = new ActivityRevision();
        $revision->setLastEditedBy($user);

        self::assertSame(
            'Jane Account',
            $revision->getLastEditorDisplayName(),
        );
    }
}
