<?php

declare(strict_types=1);

namespace App\Service\Scim;

use App\Entity\Association\AssociationYear;
use App\Entity\Register\Enums\BoardFunctions;
use App\Entity\Register\Enums\InstallationFunctions;

use function mb_strtoupper;
use function sprintf;
use function str_starts_with;
use function strtolower;
use function ucfirst;

/**
 * The stable identity and the displayed name of a group on the SCIM source.
 *
 * The externalId always names the body by its foundation hash (never by its abbreviation, which
 * a later body can reuse after an abrogation) and does not change when the body is abrogated;
 * only the displayName does, gaining the HIST_ marker and the year. The boards are counted from
 * GEWIS's founding (1982-83 is 1, so the 2025-26 board is 44), plus the fixed BOARD_Current and
 * BOARD_Boards. These names are fixed by the consumers, so each is pinned here.
 */
final readonly class ScimGroupKey
{
    public const int FOUNDING_FIRST_YEAR = 1981;

    /**
     * The external-id prefixes every group the sync creates carries, mirroring the factories
     * below. A group outside them is not ours, whatever its name.
     */
    public const array EXTERNAL_ID_PREFIXES = [
        'BODY:',
        'BOARD:',
        'STATUS:',
        'MEMBER:',
        'GROUP:',
    ];

    /**
     * The prefix of a custom group's own key scheme. A custom group carries its id under this
     * prefix as both its source key and its external identifier, so {@see isOurs()} still
     * classifies the group, and the source can adopt it on create.
     */
    public const string CUSTOM_SOURCE_KEY_PREFIX = 'GROUP:';

    private function __construct(
        public string $displayName,
        public string $externalId,
    ) {
    }

    /**
     * Whether an external identifier belongs to a group the sync creates. The commands use it to
     * tell the sync's own objects from the source's; nothing else may be deleted or adopted on
     * the strength of a name.
     */
    public static function isOurs(string $externalId): bool
    {
        foreach (self::EXTERNAL_ID_PREFIXES as $prefix) {
            if (
                str_starts_with(
                    $externalId,
                    $prefix,
                )
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * An active body. The clean name belongs to the one body that uses the abbreviation now.
     */
    public static function activeBody(
        string $abbr,
        string $foundationHash,
    ): self {
        return new self(
            displayName: 'BODY_' . $abbr,
            externalId: 'BODY:' . $foundationHash,
        );
    }

    /**
     * An abrogated body. The HIST_ marker and the abrogation year keep it apart from the body that
     * later took the same letters; the externalId stays the foundation hash, unchanged from when the
     * body was active.
     *
     * @param int $abrogationYear the calendar year the abrogation took effect
     */
    public static function abrogatedBody(
        string $abbr,
        string $foundationHash,
        int $abrogationYear,
    ): self {
        return new self(
            displayName: sprintf(
                'HIST_BODY_%s (%d)',
                $abbr,
                $abrogationYear,
            ),
            externalId: 'BODY:' . $foundationHash,
        );
    }

    /**
     * The inactive members of a fraternity. The inactive members are a separate membership of
     * the body rather than a role within it, so they get a group of their own.
     */
    public static function inactiveBody(
        string $abbr,
        string $foundationHash,
        ?int $abrogationYear = null,
    ): self {
        return new self(
            displayName: null === $abrogationYear
                ? 'BODY_' . $abbr . '_Inactive'
                : sprintf(
                    'HIST_BODY_%s_Inactive (%d)',
                    $abbr,
                    $abrogationYear,
                ),
            externalId: 'BODY:' . $foundationHash . ':inactive',
        );
    }

    /**
     * A function within a body. The group exists only while the body is active: an abrogated
     * body has no function groups, so there is no HIST_ variant here. The external identifier
     * keeps the function's Dutch value, the stable identity the decisions carry; the display name
     * uses the English case name, like the board function groups.
     */
    public static function bodyFunction(
        string $abbr,
        string $foundationHash,
        InstallationFunctions $function,
    ): self {
        return new self(
            displayName: sprintf(
                'BODY_%s_%s',
                $abbr,
                $function->name,
            ),
            externalId: 'BODY:' . $foundationHash . ':' . $function->value,
        );
    }

    /**
     * The board group for one association year. The year is counted from GEWIS's founding, so
     * `BOARD_44` is the board of 2025-26.
     */
    public static function boardYear(AssociationYear $year): self
    {
        $number = $year->getYear() - self::FOUNDING_FIRST_YEAR;

        return new self(
            displayName: 'BOARD_' . $number,
            externalId: 'BOARD:' . $number,
        );
    }

    /**
     * The group of the board in office. Its membership is recomputed from the board
     * installations around the association-year boundary (July 1st), not from a stored flag.
     */
    public static function currentBoard(): self
    {
        return new self(
            displayName: 'BOARD_Current',
            externalId: 'BOARD:current',
        );
    }

    /**
     * The group of the current board and the five before it: per the consumers, the "last five
     * boards" group is those six years together. The board that left office on July 1st is
     * therefore still in the group the day after, while BOARD_Current has already moved to the
     * new one.
     */
    public static function recentBoards(): self
    {
        return new self(
            displayName: 'BOARD_Boards',
            externalId: 'BOARD:recent',
        );
    }

    /**
     * The group for one board function: the members installed in it and not yet discharged.
     * The Plus group contains those released from the function but not yet discharged: the
     * transition in which a secretary or treasurer keeps their register rights. The function is
     * named by its English case name, so the display names read BOARD_Secretary and
     * BOARD_SecretaryPlus.
     */
    public static function boardFunction(
        BoardFunctions $function,
        bool $plus = false,
    ): self {
        $name = $function->name;

        return new self(
            displayName: $plus
                ? 'BOARD_' . $name . 'Plus'
                : 'BOARD_' . $name,
            externalId: $plus
                ? 'BOARD:' . strtolower($name) . ':plus'
                : 'BOARD:' . strtolower($name),
        );
    }

    /**
     * The group for one membership type. Active members of that type only: a graduate is not a
     * member within the meaning of the law, but the type is still tracked, so the class is named
     * for the type.
     */
    public static function status(
        string $type,
    ): self {
        return new self(
            displayName: 'MEMBER_' . ucfirst($type),
            externalId: 'MEMBER:' . $type,
        );
    }

    /**
     * The group of the formal members together: the ordinary, external and honorary members, the
     * classes that may vote at a general meeting. Kept apart from the per-class groups above, and
     * from GRADUATES: a graduate has graduate status, not membership.
     */
    public static function formalMembers(): self
    {
        return new self(
            displayName: 'MEMBERS',
            externalId: 'STATUS:members',
        );
    }

    /**
     * The group of the members with graduate status. Called graduates rather than a MEMBER_ class
     * because graduates are not members within the meaning of the law.
     */
    public static function graduates(): self
    {
        return new self(
            displayName: 'GRADUATES',
            externalId: 'STATUS:graduate',
        );
    }

    /**
     * The group of the members whose key grant is currently valid. Keyholdership is a grant with
     * an expiration, not a membership state, so it is its own group rather than a MEMBER_ class.
     */
    public static function keyholders(): self
    {
        return new self(
            displayName: 'KEYHOLDERS',
            externalId: 'STATUS:keyholders',
        );
    }

    /**
     * The external identifier of a custom group: its own id under the sync's key scheme.
     * The display name is composed once at creation, from the body's prefix and the
     * keyholders' name ({@see customDisplayName}).
     */
    public static function customExternalId(int $groupId): string
    {
        return self::CUSTOM_SOURCE_KEY_PREFIX . $groupId;
    }

    /**
     * The display name of a custom group: the body's prefix and the keyholders' name in
     * capitals, so a custom group carries the same prefix as the body's derived groups.
     */
    public static function customDisplayName(
        string $abbr,
        string $name,
    ): string {
        return 'BODY_' . $abbr . '_' . mb_strtoupper($name);
    }
}
