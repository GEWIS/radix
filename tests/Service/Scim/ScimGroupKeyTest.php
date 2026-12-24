<?php

declare(strict_types=1);

namespace App\Tests\Service\Scim;

use App\Entity\Association\AssociationYear;
use App\Entity\Register\Enums\BoardFunctions;
use App\Entity\Register\Enums\InstallationFunctions;
use App\Service\Scim\ScimGroupKey;
use PHPUnit\Framework\TestCase;

use function sprintf;

/**
 * The exact group names the consumers are provisioned with. These are the legacy names other
 * systems expect, so each one is pinned here: a body uses its abbreviation, its external
 * identifier the foundation hash, and a board year is counted from GEWIS's founding (1982-83
 * is 1).
 */
final class ScimGroupKeyTest extends TestCase
{
    public function testABodyKeepsItsAbbreviation(): void
    {
        $key = ScimGroupKey::body(
            'SKB',
            'ALV-5.2.3.1',
        );

        self::assertSame(
            'BODY_SKB',
            $key->displayName,
        );
        // The externalId is the foundation hash, which survives an abbreviation being reused.
        self::assertSame(
            'BODY:ALV-5.2.3.1',
            $key->externalId,
        );
    }

    public function testTwoBodiesWithTheSameAbbreviationKeepDistinctExternalIds(): void
    {
        $first = ScimGroupKey::body(
            'SKB',
            'ALV-5.2.3.1',
        );
        $second = ScimGroupKey::body(
            'SKB',
            'ALV-9.1.1.1',
        );

        self::assertSame(
            'BODY_SKB',
            $first->displayName,
        );
        self::assertSame(
            'BODY_SKB',
            $second->displayName,
        );
        self::assertNotSame(
            $first->externalId,
            $second->externalId,
        );
    }

    public function testABodyFunctionUsesTheEnglishNameAndDutchValue(): void
    {
        $key = ScimGroupKey::bodyFunction(
            'SKB',
            'ALV-5.2.3.1',
            InstallationFunctions::Chair,
        );

        self::assertSame(
            'BODY_SKB_Chair',
            $key->displayName,
        );
        self::assertSame(
            'BODY:ALV-5.2.3.1:Voorzitter',
            $key->externalId,
        );
    }

    public function testAnActiveBodyMembersGroupIsASeparateDrop(): void
    {
        $key = ScimGroupKey::activeBody(
            'SKB',
            'ALV-5.2.3.1',
        );

        self::assertSame(
            'BODY_SKB_Active',
            $key->displayName,
        );
        self::assertSame(
            'BODY:ALV-5.2.3.1:Active',
            $key->externalId,
        );
    }

    public function testAnInactiveBodyIsASeparateDrop(): void
    {
        $key = ScimGroupKey::inactiveBody(
            'SKB',
            'ALV-5.2.3.1',
        );

        self::assertSame(
            'BODY_SKB_Inactive',
            $key->displayName,
        );
        self::assertSame(
            'BODY:ALV-5.2.3.1:Inactive',
            $key->externalId,
        );
    }

    public function testTheChairAndSecretaryTogetherHaveTheirOwnGroup(): void
    {
        $key = ScimGroupKey::bodyChairSecretary(
            'SKB',
            'ALV-5.2.3.1',
        );

        self::assertSame(
            'BODY_SKB_ChairSecretary',
            $key->displayName,
        );
        self::assertSame(
            'BODY:ALV-5.2.3.1:ChairSecretary',
            $key->externalId,
        );
    }

    public function testTheBoardYearIsCountedFromTheFounding(): void
    {
        // The 2025-26 association year is the 44th since 1982-83.
        $key = ScimGroupKey::boardYear(AssociationYear::fromYear(2025));

        self::assertSame(
            'BOARD_44',
            $key->displayName,
        );
        self::assertSame(
            'BOARD:44',
            $key->externalId,
        );
    }

    public function testTheFirstBoardYearIsOne(): void
    {
        $key = ScimGroupKey::boardYear(AssociationYear::fromYear(1982));

        self::assertSame(
            'BOARD_1',
            $key->displayName,
        );
    }

    public function testCurrentBoardHasAFixedName(): void
    {
        $key = ScimGroupKey::currentBoard();

        self::assertSame(
            'BOARD_Current',
            $key->displayName,
        );
        self::assertSame(
            'BOARD:current',
            $key->externalId,
        );
    }

    public function testRecentBoardsHasAFixedName(): void
    {
        $key = ScimGroupKey::recentBoards();

        self::assertSame(
            'BOARD_Boards',
            $key->displayName,
        );
        self::assertSame(
            'BOARD:recent',
            $key->externalId,
        );
    }

    public function testKeyholdersHasAFixedName(): void
    {
        $key = ScimGroupKey::keyholders();

        self::assertSame(
            'KEYHOLDERS',
            $key->displayName,
        );
        self::assertSame(
            'STATUS:keyholders',
            $key->externalId,
        );
    }

    public function testEveryoneHasAFixedName(): void
    {
        $key = ScimGroupKey::everyone();

        self::assertSame(
            'EVERYONE',
            $key->displayName,
        );
        self::assertSame(
            'STATUS:everyone',
            $key->externalId,
        );
    }

    public function testABoardFunctionKeepsItsEnglishName(): void
    {
        $key = ScimGroupKey::boardFunction(BoardFunctions::Secretary);

        self::assertSame(
            'BOARD_Secretary',
            $key->displayName,
        );
        self::assertSame(
            'BOARD:secretary',
            $key->externalId,
        );
    }

    public function testABoardFunctionPlusMarksTheReleasedTransition(): void
    {
        $key = ScimGroupKey::boardFunction(
            BoardFunctions::Treasurer,
            plus: true,
        );

        self::assertSame(
            'BOARD_TreasurerPlus',
            $key->displayName,
        );
        self::assertSame(
            'BOARD:treasurer:plus',
            $key->externalId,
        );
    }

    public function testCustomGroupNamesUseAReservedPrefix(): void
    {
        self::assertSame(
            'BODY_SKB_STUDY',
            ScimGroupKey::customDisplayName(
                'SKB',
                'study',
            ),
        );
        self::assertSame(
            'GROUP_STUDY',
            ScimGroupKey::customDisplayName(
                null,
                'study',
            ),
        );
        self::assertSame(
            'GROUP_STUDY',
            ScimGroupKey::customPrefix(null) . 'STUDY',
        );
    }

    public function testEveryFactoryProducesAnOursExternalId(): void
    {
        // The prefix list and the factories must not diverge: the commands delete or adopt by
        // the prefix, so a factory outside it would leave an object the sync never cleans up.
        $keys = [
            ScimGroupKey::body(
                'SKB',
                'ALV-5.2.3.1',
            ),
            ScimGroupKey::activeBody(
                'SKB',
                'ALV-5.2.3.1',
            ),
            ScimGroupKey::inactiveBody(
                'SKB',
                'ALV-5.2.3.1',
            ),
            ScimGroupKey::bodyChairSecretary(
                'SKB',
                'ALV-5.2.3.1',
            ),
            ScimGroupKey::bodyFunction(
                'SKB',
                'ALV-5.2.3.1',
                InstallationFunctions::Chair,
            ),
            ScimGroupKey::boardYear(
                AssociationYear::fromYear(2025),
            ),
            ScimGroupKey::currentBoard(),
            ScimGroupKey::recentBoards(),
            ScimGroupKey::boardFunction(
                BoardFunctions::Secretary,
            ),
            ScimGroupKey::status('ordinary'),
            ScimGroupKey::formalMembers(),
            ScimGroupKey::graduates(),
            ScimGroupKey::everyone(),
            ScimGroupKey::keyholders(),
        ];

        foreach ($keys as $key) {
            self::assertTrue(
                ScimGroupKey::isOurs($key->externalId),
                sprintf(
                    '%s is not recognised as ours.',
                    $key->externalId,
                ),
            );
        }

        self::assertFalse(
            ScimGroupKey::isOurs('akadmin'),
        );
        self::assertFalse(
            ScimGroupKey::isOurs(''),
        );
    }
}
