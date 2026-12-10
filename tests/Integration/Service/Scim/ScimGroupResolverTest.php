<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service\Scim;

use App\DataFixtures\Member\MemberPopulationFixture;
use App\Entity\Association\AssociationYear;
use App\Entity\Association\BoardMember;
use App\Entity\Association\Keyholder;
use App\Entity\Register\Enums\InstallationFunctions;
use App\Entity\Register\Enums\MembershipTypes;
use App\Entity\User\Enums\ScimGroupStatus;
use App\Repository\Association\BoardMemberRepository;
use App\Repository\Association\BodyMemberRepository;
use App\Repository\Association\BodyRepository;
use App\Repository\Association\KeyholderRepository;
use App\Repository\Association\MemberRepository;
use App\Service\Scim\ScimGroupKey;
use App\Service\Scim\ScimGroupResolver;
use App\Tests\Integration\DatabaseTestCase;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;

use function array_filter;
use function array_map;
use function array_unique;
use function array_values;
use function range;

/**
 * The resolver turns a group source key into the name, identifier and membership the projection
 * has. The board and status groups are the newest kinds, so each is pinned against the seed.
 */
final class ScimGroupResolverTest extends DatabaseTestCase
{
    public function testItResolvesTheCurrentBoardGroupToTheServingBoard(): void
    {
        // One clock for the resolution and for the expectation, so the two cannot disagree
        // about what "now" is.
        $on = new DateTimeImmutable();

        $group = self::getContainer()->get(ScimGroupResolver::class)
            ->resolve(
                ScimGroupResolver::BOARD_CURRENT,
                $on,
            );

        self::assertNotNull($group);
        self::assertSame(
            'BOARD_Current',
            $group->displayName,
        );
        self::assertSame(
            'BOARD:current',
            $group->externalId,
        );

        // The group has the members installed, not released and not discharged by that date: a
        // released board leaves it on its release date, not at the later discharge.
        $expected = array_values(array_map(
            static fn (BoardMember $boardMember): int => $boardMember->member->lidnr,
            array_filter(
                self::getContainer()->get(BoardMemberRepository::class)->findAll(),
                static fn (BoardMember $boardMember): bool => $boardMember->installDate <= $on
                    && (null === $boardMember->releaseDate || $boardMember->releaseDate > $on)
                    && (null === $boardMember->dischargeDate || $boardMember->dischargeDate > $on),
            ),
        ));
        self::assertEqualsCanonicalizing(
            $expected,
            $group->memberLidnrs,
        );
    }

    public function testItResolvesTheRecentBoardsGroupAsTheUnionOfSixYears(): void
    {
        $on = new DateTimeImmutable();

        $group = self::getContainer()->get(ScimGroupResolver::class)
            ->resolve(
                ScimGroupResolver::BOARD_RECENT,
                $on,
            );

        self::assertNotNull($group);
        self::assertSame(
            'BOARD_Boards',
            $group->displayName,
        );

        self::assertEqualsCanonicalizing(
            $this->unionOfBoardYears(AssociationYear::fromDate($on)->getYear()),
            $group->memberLidnrs,
        );
    }

    public function testItResolvesANumericBoardYearKeyToThatYearsBoard(): void
    {
        // The seed's board from one term ago: six seats, installed from 1 July of the
        // association year before the current one. The year the key names is counted from the
        // founding, the way the fixture counts it.
        $previousKey = (string) (
            AssociationYear::fromDate(new DateTimeImmutable())->getYear()
                - 1
                - ScimGroupKey::FOUNDING_FIRST_YEAR
        );

        $group = self::getContainer()->get(ScimGroupResolver::class)
            ->resolve(
                $previousKey,
            );

        self::assertNotNull($group);
        self::assertSame(
            'BOARD_' . $previousKey,
            $group->displayName,
        );
        self::assertSame(
            'BOARD:' . $previousKey,
            $group->externalId,
        );
        self::assertEqualsCanonicalizing(
            [
                8054,
                8055,
                8056,
                8057,
                8058,
                8059,
            ],
            $group->memberLidnrs,
        );
    }

    public function testItResolvesTheFormalMembersStatusGroup(): void
    {
        $group = self::getContainer()->get(ScimGroupResolver::class)
            ->resolve(
                ScimGroupResolver::STATUS_MEMBERS,
            );

        self::assertNotNull($group);
        self::assertSame(
            'MEMBERS',
            $group->displayName,
        );
        self::assertSame(
            'STATUS:members',
            $group->externalId,
        );

        // The formal classes together: the active ordinary, external and honorary members.
        $memberRepository = self::getContainer()->get(MemberRepository::class);
        $expected = [];
        foreach (
            [
                MembershipTypes::Ordinary,
                MembershipTypes::External,
                MembershipTypes::Honorary,
            ] as $type
        ) {
            $expected = [
                ...$expected,
                ...$memberRepository->findActiveLidnrsByType($type),
            ];
        }

        self::assertEqualsCanonicalizing(
            array_values(array_unique($expected)),
            $group->memberLidnrs,
        );
    }

    #[DataProvider('membershipTypeStatuses')]
    public function testItResolvesAMembershipTypeStatusGroup(
        ScimGroupStatus $status,
        string $displayName,
    ): void {
        $group = self::getContainer()->get(ScimGroupResolver::class)
            ->resolve(
                $status->value,
            );

        self::assertNotNull($group);
        self::assertSame(
            $displayName,
            $group->displayName,
        );
        self::assertSame(
            'MEMBER:' . $status->value,
            $group->externalId,
        );
        self::assertSame(
            self::getContainer()->get(MemberRepository::class)->findActiveLidnrsByType(
                $status->membershipType(),
            ),
            $group->memberLidnrs,
        );
    }

    /**
     * @return iterable<string, array{ScimGroupStatus, string}>
     */
    public static function membershipTypeStatuses(): iterable
    {
        yield 'ordinary' => [
            ScimGroupStatus::Ordinary,
            'MEMBER_Ordinary',
        ];

        yield 'external' => [
            ScimGroupStatus::External,
            'MEMBER_External',
        ];

        yield 'graduate' => [
            ScimGroupStatus::Graduate,
            'MEMBER_Graduate',
        ];

        yield 'honorary' => [
            ScimGroupStatus::Honorary,
            'MEMBER_Honorary',
        ];
    }

    /**
     * The membership of an abrogated body is frozen at the abrogation date: the body holds no
     * current members once it is abrogated, so the group can only be the membership the body
     * had when it was abrogated.
     */
    public function testAnAbrogatedBodyKeepsTheMembershipItHadAtTheAbrogation(): void
    {
        $body = null;
        foreach (self::getContainer()->get(BodyRepository::class)->findAbrogated() as $candidate) {
            if ('VIER' === $candidate->abbr) {
                $body = $candidate;

                break;
            }
        }

        self::assertNotNull(
            $body,
            'The seed must hold the abrogated body VIER.',
        );

        $resolved = self::getContainer()->get(ScimGroupResolver::class)->resolve(
            $body->foundation->getHash(),
        );

        self::assertNotNull($resolved);
        self::assertSame(
            'HIST_BODY_VIER (2025)',
            $resolved->displayName,
        );
        self::assertEqualsCanonicalizing(
            [
                8070,
                8071,
                8103,
            ],
            $resolved->memberLidnrs,
        );

        // The body holds no current members: the membership above is the frozen one, not the
        // body's membership today.
        self::assertSame(
            [],
            self::getContainer()->get(BodyMemberRepository::class)->findCurrentMemberLidnrs(
                (int) $body->id,
            ),
        );
    }

    /**
     * The refs a member's user sync resyncs once its SCIM id exists: the derived groups the
     * projection places the member in, pinned against the seed rather than read back from the
     * resolver.
     */
    public function testRefsForMemberPinsTheSeedDerivedKeysOfAMember(): void
    {
        $resolver = self::getContainer()->get(ScimGroupResolver::class);

        // The seed's member 8000 is in no body and on no board, so the derived refs are the
        // association-wide groups alone: the two board groups and every status group.
        self::assertSame(
            [
                'current',
                'recent',
                'members',
                'graduates',
                'keyholders',
                'ordinary',
                'external',
                'graduate',
                'honorary',
            ],
            $resolver->refsForMember(8000),
        );

        // The seed's released-but-undischarged board secretary keeps the function's Plus group
        // and none of the current board's functions: the transition group is the only board
        // function ref they have.
        $refs = $resolver->refsForMember(8055);
        self::assertContains(
            'function:Secretaris:plus',
            $refs,
        );
        self::assertNotContains(
            'function:Secretaris',
            $refs,
        );
        self::assertContains(
            'current',
            $refs,
        );
    }

    public function testItResolvesTheGraduatesStatusGroup(): void
    {
        $group = self::getContainer()->get(ScimGroupResolver::class)
            ->resolve(
                ScimGroupResolver::STATUS_GRADUATES,
            );

        self::assertNotNull($group);
        self::assertSame(
            'GRADUATES',
            $group->displayName,
        );
        self::assertSame(
            self::getContainer()->get(MemberRepository::class)->findActiveLidnrsByType(MembershipTypes::Graduate),
            $group->memberLidnrs,
        );
    }

    public function testItResolvesABoardFunctionGroupToTheServingMember(): void
    {
        $group = self::getContainer()->get(ScimGroupResolver::class)
            ->resolve(
                'function:Secretaris',
            );

        self::assertNotNull($group);
        self::assertSame(
            'BOARD_Secretary',
            $group->displayName,
        );
        self::assertSame(
            'BOARD:secretary',
            $group->externalId,
        );
        // The current board's secretary, the second seat of the current term.
        self::assertSame(
            [MemberPopulationFixture::BOARD + 1],
            $group->memberLidnrs,
        );
    }

    public function testItResolvesTheReleasedButUndischargedGroup(): void
    {
        $group = self::getContainer()->get(ScimGroupResolver::class)
            ->resolve(
                'function:Secretaris:plus',
            );

        self::assertNotNull($group);
        self::assertSame(
            'BOARD_SecretaryPlus',
            $group->displayName,
        );
        self::assertSame(
            'BOARD:secretary:plus',
            $group->externalId,
        );
        // The seed's previous board is released but not discharged; its secretary, the second
        // seat of that term, is in the Plus group rather than the current one.
        self::assertSame(
            [8055],
            $group->memberLidnrs,
        );
    }

    public function testItResolvesTheKeyholdersStatusGroupToTheCurrentGrants(): void
    {
        $group = self::getContainer()->get(ScimGroupResolver::class)
            ->resolve(
                ScimGroupResolver::STATUS_KEYHOLDERS,
            );

        self::assertNotNull($group);
        self::assertSame(
            'KEYHOLDERS',
            $group->displayName,
        );
        self::assertSame(
            'STATUS:keyholders',
            $group->externalId,
        );

        // The seed grants one current key and withdraws the other; the group has the member of
        // the grant that is still valid.
        $currentLidnrs = array_values(array_map(
            static fn (Keyholder $keyholder): int => $keyholder->member->lidnr,
            array_filter(
                self::getContainer()->get(KeyholderRepository::class)->findAll(),
                static fn (Keyholder $keyholder): bool => $keyholder->isCurrent(),
            ),
        ));
        self::assertEqualsCanonicalizing(
            $currentLidnrs,
            $group->memberLidnrs,
        );
    }

    public function testItResolvesABodyFunctionGroupToTheCurrentOfficeholders(): void
    {
        $chair = null;
        foreach (self::getContainer()->get(BodyMemberRepository::class)->findAll() as $bodyMember) {
            if (
                InstallationFunctions::Chair === $bodyMember->function
                && $bodyMember->isCurrent()
            ) {
                $chair = $bodyMember;

                break;
            }
        }

        self::assertNotNull(
            $chair,
            'The seed must have a current chair.',
        );
        $hash = $chair->body->foundation->getHash();
        $group = self::getContainer()->get(ScimGroupResolver::class)->resolve(
            ScimGroupResolver::bodyFunctionKey(
                $hash,
                InstallationFunctions::Chair,
            ),
        );

        self::assertNotNull($group);
        self::assertSame(
            'BODY_' . $chair->body->abbr . '_Chair',
            $group->displayName,
        );
        self::assertSame(
            'BODY:' . $hash . ':' . InstallationFunctions::Chair->value,
            $group->externalId,
        );
        self::assertContains(
            $chair->member->lidnr,
            $group->memberLidnrs,
        );
    }

    public function testAnAbrogatedBodyHasNoFunctionGroups(): void
    {
        $body = null;
        foreach (self::getContainer()->get(BodyRepository::class)->findAbrogated() as $candidate) {
            $hasFunction = false;
            foreach (
                self::getContainer()->get(BodyMemberRepository::class)->findFunctionsByBody(
                    (int) $candidate->id,
                ) as $function
            ) {
                if ($function->isAdministrative()) {
                    continue;
                }

                $hasFunction = true;
                break;
            }

            if ($hasFunction) {
                $body = $candidate;

                break;
            }
        }

        self::assertNotNull(
            $body,
            'The seed must have an abrogated body with installations.',
        );

        $resolver = self::getContainer()->get(ScimGroupResolver::class);
        $hash = $body->foundation->getHash();

        // The body itself still resolves: its membership is frozen at the abrogation date.
        self::assertNotNull(
            $resolver->resolve(
                $hash,
            ),
        );

        $chairKey = ScimGroupResolver::bodyFunctionKey(
            $hash,
            InstallationFunctions::Chair,
        );
        self::assertNotContains(
            $chairKey,
            $resolver->refsForBody(
                $hash,
            ),
            'An abrogated body owns no function groups.',
        );
        self::assertNull(
            $resolver->resolve(
                $chairKey,
            ),
        );
        self::assertNotContains(
            $chairKey,
            $resolver->allSourceKeys(),
        );
    }

    public function testTheInactiveFraternityGroupIsSeparateFromTheActiveBody(): void
    {
        $inactive = null;
        foreach (self::getContainer()->get(BodyMemberRepository::class)->findAll() as $bodyMember) {
            if (
                InstallationFunctions::InactiveMember === $bodyMember->function
                && $bodyMember->isCurrent()
            ) {
                $inactive = $bodyMember;

                break;
            }
        }

        self::assertNotNull(
            $inactive,
            'The seed must have a current inactive fraternity member.',
        );
        $hash = $inactive->body->foundation->getHash();
        $resolver = self::getContainer()->get(ScimGroupResolver::class);

        $active = $resolver->resolve(
            $hash,
        );
        self::assertNotNull($active);
        self::assertNotContains(
            $inactive->member->lidnr,
            $active->memberLidnrs,
        );

        $inactiveGroup = $resolver->resolve(
            $hash . ScimGroupResolver::BODY_INACTIVE_SUFFIX,
        );
        self::assertNotNull($inactiveGroup);
        self::assertSame(
            'BODY_' . $inactive->body->abbr . '_Inactive',
            $inactiveGroup->displayName,
        );
        self::assertContains(
            $inactive->member->lidnr,
            $inactiveGroup->memberLidnrs,
        );
    }

    public function testGroupForFillsTheSourceLinkOfEachKind(): void
    {
        $resolver = self::getContainer()->get(ScimGroupResolver::class);

        $board = $resolver->groupFor(
            ScimGroupResolver::BOARD_CURRENT,
            'BOARD_Current',
        );
        self::assertNotNull($board);
        self::assertTrue($board->derived);
        self::assertSame(
            ScimGroupResolver::BOARD_CURRENT,
            $board->boardMarker,
        );
        self::assertNull($board->body);
        self::assertNull($board->boardYear);
        self::assertNull($board->status);

        $year = $resolver->groupFor(
            '44',
            'BOARD_44',
        );
        self::assertNotNull($year);
        self::assertSame(
            2025,
            $year->boardYear,
        );
        self::assertNull($year->boardMarker);

        $status = $resolver->groupFor(
            ScimGroupResolver::STATUS_KEYHOLDERS,
            'KEYHOLDERS',
        );
        self::assertNotNull($status);
        self::assertSame(
            ScimGroupStatus::Keyholders,
            $status->status,
        );
        self::assertNull($status->body);

        $inactive = null;
        foreach (self::getContainer()->get(BodyMemberRepository::class)->findAll() as $bodyMember) {
            if (
                InstallationFunctions::InactiveMember === $bodyMember->function
                && $bodyMember->isCurrent()
            ) {
                $inactive = $bodyMember;

                break;
            }
        }

        self::assertNotNull(
            $inactive,
            'The seed must have a current inactive fraternity member.',
        );
        $inactiveGroup = $resolver->groupFor(
            $inactive->body->foundation->getHash() . ScimGroupResolver::BODY_INACTIVE_SUFFIX,
            'BODY_X_Inactive',
        );
        self::assertNotNull($inactiveGroup);
        self::assertTrue($inactiveGroup->inactiveMembersGroup);
        self::assertSame(
            $inactive->body->foundation->getHash(),
            $inactiveGroup->body?->foundation->getHash(),
        );
        self::assertNull($inactiveGroup->bodyFunction);

        $function = $resolver->groupFor(
            ScimGroupResolver::bodyFunctionKey(
                $inactive->body->foundation->getHash(),
                InstallationFunctions::Chair,
            ),
            'BODY_X_Chair',
        );
        self::assertNotNull($function);
        self::assertSame(
            InstallationFunctions::Chair,
            $function->bodyFunction,
        );
        self::assertNotNull($function->body);
    }

    public function testACustomKeyIsNeitherResolvableNorLinkable(): void
    {
        $resolver = self::getContainer()->get(ScimGroupResolver::class);

        self::assertNull($resolver->resolve('GROUP:17'));
        self::assertNull($resolver->groupFor('GROUP:17', 'Study group'));
    }

    public function testTheEnumerationsCoverTheGroupsTheSyncProduces(): void
    {
        $resolver = self::getContainer()->get(ScimGroupResolver::class);

        $all = $resolver->allSourceKeys();
        foreach (
            [
                ScimGroupResolver::BOARD_CURRENT,
                ScimGroupResolver::BOARD_RECENT,
                ScimGroupResolver::STATUS_MEMBERS,
                ScimGroupResolver::STATUS_GRADUATES,
                ScimGroupResolver::STATUS_KEYHOLDERS,
            ] as $expected
        ) {
            self::assertContains(
                $expected,
                $all,
            );
        }

        foreach (ScimGroupStatus::cases() as $status) {
            self::assertContains(
                $status->value,
                $all,
            );
        }

        $bodyKeys = $resolver->refsForBody(
            $this->aBodyHash(),
        );
        foreach ($resolver->associationWideSourceKeys() as $key) {
            self::assertNotContains(
                $key,
                $bodyKeys,
                'An association-wide group is not a body group.',
            );
        }
    }

    /**
     * A body hash the seed resolves, for the enumeration tests.
     */
    private function aBodyHash(): string
    {
        foreach (self::getContainer()->get(BodyMemberRepository::class)->findAll() as $bodyMember) {
            if (InstallationFunctions::Chair === $bodyMember->function) {
                return $bodyMember->body->foundation->getHash();
            }
        }

        self::markTestSkipped('The seed must have a body.');
    }

    /**
     * @return list<int>
     */
    private function unionOfBoardYears(int $currentFirstYear): array
    {
        $repo = self::getContainer()->get(BoardMemberRepository::class);
        $memberLidnrs = [];
        foreach (
            range(
                $currentFirstYear - 5,
                $currentFirstYear,
            ) as $firstYear
        ) {
            $memberLidnrs = [
                ...$memberLidnrs,
                ...$repo->findMembersOfAssociationYear($firstYear),
            ];
        }

        return array_values(array_unique($memberLidnrs));
    }
}
