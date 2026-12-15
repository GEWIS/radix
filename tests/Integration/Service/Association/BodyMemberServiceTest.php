<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service\Association;

use App\Entity\Association\Body;
use App\Repository\Association\BodyRepository;
use App\Service\Association\BodyMemberService;
use App\Tests\Integration\DatabaseTestCase;
use App\ViewModel\Association\BodyMembership;

use function array_map;

/**
 * Who is in a body is not stored anywhere: it is read from the installations the decisions left behind. These pin the
 * reading, since a body's page and the members overview both show what comes out of it.
 */
final class BodyMemberServiceTest extends DatabaseTestCase
{
    public function testTheChairIsListedFirst(): void
    {
        $members = $this->service()->membersOf($this->body('GETÉST'));

        self::assertNotEmpty($members->active);
        self::assertContains(
            'Chair',
            $members->active[0]->functions,
        );
    }

    /**
     * Being a member is what everyone in a body is, so it is not a function worth naming beside a member's name.
     */
    public function testPlainMembershipIsNotNamedAsAFunction(): void
    {
        $members = $this->service()->membersOf($this->body('GETÉST'));

        foreach ($members->active as $membership) {
            self::assertNotContains(
                'Member',
                $membership->functions,
            );
        }
    }

    /**
     * A body that was abrogated has no members any more, so everyone it ever had is a former member.
     */
    public function testAnAbrogatedBodyHasOnlyFormerMembers(): void
    {
        $former = $this->service()->membersOf($this->body(
            'GETÉST',
            true,
        ));

        self::assertSame(
            [],
            $former->active,
        );
        self::assertSame(
            [],
            $former->inactive,
        );
    }

    /**
     * No member is in two of the lists at once: a member who was discharged and installed again is a current member,
     * not a former one.
     */
    public function testTheListsDoNotOverlap(): void
    {
        $members = $this->service()->membersOf($this->body('GETÉST'));

        $current = array_map(
            static fn (BodyMembership $membership): int => $membership->member->lidnr,
            $members->active,
        );

        foreach ($members->former as $member) {
            self::assertNotContains(
                $member->lidnr,
                $current,
            );
        }
    }

    private function service(): BodyMemberService
    {
        return self::getContainer()->get(BodyMemberService::class);
    }

    private function body(
        string $abbr,
        bool $abrogated = false,
    ): Body {
        foreach (self::getContainer()->get(BodyRepository::class)->findAllByAbbr($abbr) as $body) {
            if ($body->isAbrogated() !== $abrogated) {
                continue;
            }

            return $body;
        }

        self::fail('The seed is expected to contain such a body.');
    }
}
