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
use App\Service\Scim\ScimGroupCatalog;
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
                ScimGroupKey::BOARD_CURRENT,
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
                ScimGroupKey::BOARD_RECENT,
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
                ScimGroupStatus::Members->value,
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

        yield 'honorary' => [
            ScimGroupStatus::Honorary,
            'MEMBER_Honorary',
        ];
    }

    public function testItResolvesEveryoneAsEveryActiveMembershipTypeTogether(): void
    {
        $group = self::getContainer()->get(ScimGroupResolver::class)
            ->resolve(
                ScimGroupStatus::Everyone->value,
            );

        self::assertNotNull($group);
        self::assertSame(
            'EVERYONE',
            $group->displayName,
        );
        self::assertSame(
            'STATUS:everyone',
            $group->externalId,
        );

        self::assertEqualsCanonicalizing(
            self::getContainer()->get(MemberRepository::class)->findActiveLidnrsByType(null),
            $group->memberLidnrs,
        );
    }

    public function testTheGraduatesGroupIsTheOnlyGroupForGraduateStatus(): void
    {
        self::assertNull(
            ScimGroupStatus::tryFrom('graduate'),
        );
        self::assertNull(
            self::getContainer()->get(ScimGroupResolver::class)->resolve('graduate'),
        );
    }

    /**
     * An abrogated body is not synced at all, even when an active body shares its
     * abbreviation: the active body keeps the clean name and its foundation hash is the
     * external identifier.
     */
    public function testAnAbrogatedBodyIsNotSynced(): void
    {
        $bodies = self::getContainer()->get(BodyRepository::class)->findAllByAbbr('GETÉST');
        $active = null;
        $abrogated = null;
        foreach ($bodies as $body) {
            if ($body->isAbrogated()) {
                $abrogated = $body;
            } else {
                $active = $body;
            }
        }

        self::assertNotNull(
            $active,
            'The seed must contain an active GETÉST body.',
        );
        self::assertNotNull(
            $abrogated,
            'The seed must contain an abrogated GETÉST body.',
        );

        $resolver = self::getContainer()->get(ScimGroupResolver::class);
        $activeHash = $active->foundation->getHash();
        $abrogatedHash = $abrogated->foundation->getHash();

        $resolved = $resolver->resolve($activeHash);
        self::assertNotNull($resolved);
        self::assertSame(
            'BODY_GETÉST',
            $resolved->displayName,
        );
        self::assertSame(
            'BODY:' . $activeHash,
            $resolved->externalId,
        );

        self::assertNull($resolver->resolve($abrogatedHash));
        self::assertSame(
            [],
            $resolver->refsForBody($abrogatedHash),
        );
        self::assertNotContains(
            $abrogatedHash,
            $resolver->allSourceKeys(),
        );
        self::assertNotContains(
            $abrogatedHash . ScimGroupKey::BODY_INACTIVE_SUFFIX,
            $resolver->allSourceKeys(),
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
                'everyone',
                'members',
                'graduates',
                'keyholders',
                'ordinary',
                'external',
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
                ScimGroupStatus::Graduates->value,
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
                ScimGroupStatus::Keyholders->value,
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
            ScimGroupKey::bodyFunctionKey(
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

        self::assertNull($resolver->resolve($hash));
        self::assertSame(
            [],
            $resolver->refsForBody(
                $hash,
            ),
            'An abrogated body owns no groups.',
        );

        $chairKey = ScimGroupKey::bodyFunctionKey(
            $hash,
            InstallationFunctions::Chair,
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
        self::assertNotContains(
            $hash,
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

        $topLevel = $resolver->resolve(
            $hash,
        );
        self::assertNotNull($topLevel);
        self::assertSame(
            'BODY_' . $inactive->body->abbr,
            $topLevel->displayName,
        );
        self::assertSame(
            'BODY:' . $hash,
            $topLevel->externalId,
        );
        self::assertContains(
            $inactive->member->lidnr,
            $topLevel->memberLidnrs,
        );

        $activeGroup = $resolver->resolve(
            $hash . ScimGroupKey::BODY_ACTIVE_SUFFIX,
        );
        self::assertNotNull($activeGroup);
        self::assertSame(
            'BODY_' . $inactive->body->abbr . '_Active',
            $activeGroup->displayName,
        );
        self::assertSame(
            'BODY:' . $hash . ':Active',
            $activeGroup->externalId,
        );
        self::assertNotContains(
            $inactive->member->lidnr,
            $activeGroup->memberLidnrs,
        );

        $inactiveGroup = $resolver->resolve(
            $hash . ScimGroupKey::BODY_INACTIVE_SUFFIX,
        );
        self::assertNotNull($inactiveGroup);
        self::assertSame(
            'BODY_' . $inactive->body->abbr . '_Inactive',
            $inactiveGroup->displayName,
        );
        self::assertSame(
            'BODY:' . $hash . ':Inactive',
            $inactiveGroup->externalId,
        );
        self::assertContains(
            $inactive->member->lidnr,
            $inactiveGroup->memberLidnrs,
        );

        self::assertEqualsCanonicalizing(
            $topLevel->memberLidnrs,
            array_values(array_unique([
                ...$activeGroup->memberLidnrs,
                ...$inactiveGroup->memberLidnrs,
            ])),
        );
    }

    public function testTheChairSecretaryGroupContainsBothFunctionGroups(): void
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

        self::assertNotNull($chair);
        $hash = $chair->body->foundation->getHash();
        $resolver = self::getContainer()->get(ScimGroupResolver::class);

        $combined = $resolver->resolve(
            $hash . ScimGroupKey::BODY_CHAIR_SECRETARY_SUFFIX,
        );
        self::assertNotNull($combined);
        self::assertSame(
            'BODY_' . $chair->body->abbr . '_ChairSecretary',
            $combined->displayName,
        );
        self::assertSame(
            'BODY:' . $hash . ':ChairSecretary',
            $combined->externalId,
        );

        $chairGroup = $resolver->resolve(
            ScimGroupKey::bodyFunctionKey(
                $hash,
                InstallationFunctions::Chair,
            ),
        );
        $secretaryGroup = $resolver->resolve(
            ScimGroupKey::bodyFunctionKey(
                $hash,
                InstallationFunctions::Secretary,
            ),
        );
        self::assertNotNull($chairGroup);
        self::assertNotNull($secretaryGroup);
        self::assertEqualsCanonicalizing(
            array_values(array_unique([
                ...$chairGroup->memberLidnrs,
                ...$secretaryGroup->memberLidnrs,
            ])),
            $combined->memberLidnrs,
        );
    }

    public function testGroupForLinksBodyGroupsAndSetsSourceKeys(): void
    {
        $catalog = self::getContainer()->get(ScimGroupCatalog::class);

        $board = $catalog->groupFor(
            ScimGroupKey::BOARD_CURRENT,
            'BOARD_Current',
        );
        self::assertNotNull($board);
        self::assertTrue($board->derived);
        self::assertSame(
            ScimGroupKey::BOARD_CURRENT,
            $board->sourceKey,
        );
        self::assertNull($board->body);

        $year = $catalog->groupFor(
            '44',
            'BOARD_44',
        );
        self::assertNotNull($year);
        self::assertSame(
            '44',
            $year->sourceKey,
        );

        $status = $catalog->groupFor(
            ScimGroupStatus::Keyholders->value,
            'KEYHOLDERS',
        );
        self::assertNotNull($status);
        self::assertSame(
            ScimGroupStatus::Keyholders->value,
            $status->sourceKey,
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
        $hash = $inactive->body->foundation->getHash();

        foreach (
            [
                ScimGroupKey::BODY_INACTIVE_SUFFIX => 'BODY_X_Inactive',
                ScimGroupKey::BODY_ACTIVE_SUFFIX => 'BODY_X_Active',
                ScimGroupKey::BODY_CHAIR_SECRETARY_SUFFIX => 'BODY_X_ChairSecretary',
            ] as $suffix => $displayName
        ) {
            $group = $catalog->groupFor(
                $hash . $suffix,
                $displayName,
            );
            self::assertNotNull($group);
            self::assertSame(
                $hash . $suffix,
                $group->sourceKey,
            );
            self::assertSame(
                $hash,
                $group->body?->foundation->getHash(),
            );
        }

        $functionKey = ScimGroupKey::bodyFunctionKey(
            $hash,
            InstallationFunctions::Chair,
        );
        $function = $catalog->groupFor(
            $functionKey,
            'BODY_X_Chair',
        );
        self::assertNotNull($function);
        self::assertSame(
            $functionKey,
            $function->sourceKey,
        );
        self::assertSame(
            $hash,
            $function->body?->foundation->getHash(),
        );
    }

    public function testACustomKeyIsNeitherResolvableNorLinkable(): void
    {
        $resolver = self::getContainer()->get(ScimGroupResolver::class);
        $catalog = self::getContainer()->get(ScimGroupCatalog::class);

        self::assertNull($resolver->resolve('GROUP:17'));
        self::assertNull($catalog->groupFor('GROUP:17', 'Study group'));
    }

    public function testTheEnumerationsCoverTheGroupsTheSyncProduces(): void
    {
        $resolver = self::getContainer()->get(ScimGroupResolver::class);

        $all = $resolver->allSourceKeys();
        foreach (
            [
                ScimGroupKey::BOARD_CURRENT,
                ScimGroupKey::BOARD_RECENT,
                ScimGroupStatus::Members->value,
                ScimGroupStatus::Graduates->value,
                ScimGroupStatus::Keyholders->value,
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
        self::assertContains(
            $this->aBodyHash() . ScimGroupKey::BODY_CHAIR_SECRETARY_SUFFIX,
            $bodyKeys,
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
