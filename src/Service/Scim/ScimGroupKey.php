<?php

declare(strict_types=1);

namespace App\Service\Scim;

use App\Entity\Association\AssociationYear;
use App\Entity\Register\Enums\BoardFunctions;
use App\Entity\Register\Enums\InstallationFunctions;

use function in_array;
use function mb_strlen;
use function mb_strtoupper;
use function mb_substr;
use function sprintf;
use function str_starts_with;
use function strtolower;
use function trim;
use function ucfirst;

/**
 * The stable identity and the displayed name of a group on the SCIM source.
 *
 * The externalId always names a body by its foundation hash, never by its abbreviation. The
 * displayName uses the abbreviation, which is unique among the active bodies the sync pushes.
 * A fraternity has a top-level group and active and inactive member groups; every body has a
 * combined chair-secretary group and its function groups. The boards are counted from GEWIS's
 * founding (1982-83 is 1, so the 2025-26 board is 44), plus the fixed BOARD_Current and
 * BOARD_Boards. The status groups are EVERYONE, MEMBERS, GRADUATES and KEYHOLDERS, next to the
 * per-type formal membership groups. These names are fixed by the consumers, so each is pinned
 * here.
 */
final readonly class ScimGroupKey
{
    public const int FOUNDING_FIRST_YEAR = 1981;

    public const string BOARD_CURRENT = 'current';
    public const string BOARD_RECENT = 'recent';
    public const string BOARD_FUNCTION_PREFIX = 'function:';
    public const string BOARD_FUNCTION_PLUS_SUFFIX = ':plus';
    public const string BODY_ACTIVE_SUFFIX = ':Active';
    public const string BODY_INACTIVE_SUFFIX = ':Inactive';
    public const string BODY_CHAIR_SECRETARY_SUFFIX = ':ChairSecretary';

    public const string BODY_ACTIVE_MARKER = 'active';
    public const string BODY_INACTIVE_MARKER = 'inactive';
    public const string BODY_CHAIR_SECRETARY_MARKER = 'chair-secretary';

    /**
     * The external-id prefixes every group the sync creates uses, mirroring the factories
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
     * The prefix of a custom group's own key scheme. A custom group stores its id under this
     * prefix as both its source key and its external identifier, so {@see isOurs()} still
     * classifies the group, and the source can adopt it on create.
     */
    public const string CUSTOM_SOURCE_KEY_PREFIX = 'GROUP:';

    /**
     * The display-name prefix of association-wide custom groups. Authentik correlates groups by
     * displayName tenant-wide and adopts an existing native group with the same name on create;
     * every custom group therefore lives under a reserved prefix, the body prefix for body
     * groups and this one for association-wide groups.
     */
    public const string UNLINKED_CUSTOM_PREFIX = 'GROUP_';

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
     * A body's own group. For a fraternity this is the top-level group of all current members,
     * active and inactive together; every other kind of body has only active members. The clean
     * name belongs to the one body that uses the abbreviation now.
     */
    public static function body(
        string $abbr,
        string $foundationHash,
    ): self {
        return new self(
            displayName: 'BODY_' . $abbr,
            externalId: 'BODY:' . $foundationHash,
        );
    }

    /**
     * The active members of a fraternity, the first of the two groups the fraternity's top-level
     * group contains.
     */
    public static function activeBody(
        string $abbr,
        string $foundationHash,
    ): self {
        return new self(
            displayName: 'BODY_' . $abbr . '_Active',
            externalId: 'BODY:' . $foundationHash . ':Active',
        );
    }

    /**
     * The inactive members of a fraternity. The inactive members are a separate membership of
     * the body rather than a role within it, so they get a group of their own.
     */
    public static function inactiveBody(
        string $abbr,
        string $foundationHash,
    ): self {
        return new self(
            displayName: 'BODY_' . $abbr . '_Inactive',
            externalId: 'BODY:' . $foundationHash . ':Inactive',
        );
    }

    /**
     * The chair and secretary together, so a consumer that can use only one group can still
     * grant the chair and secretary the same access as the two function groups separately.
     */
    public static function bodyChairSecretary(
        string $abbr,
        string $foundationHash,
    ): self {
        return new self(
            displayName: 'BODY_' . $abbr . '_ChairSecretary',
            externalId: 'BODY:' . $foundationHash . ':ChairSecretary',
        );
    }

    /**
     * A function within a body. The group exists only while the body is active: an abrogated
     * body has no groups at all. The external identifier keeps the function's Dutch value, the
     * stable identity the decisions carry; the display name uses the English case name, like the
     * board function groups.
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
        $number = self::boardNumberForYear($year->getYear());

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
     * The top-level group of everyone with a current membership or graduate status: the formal
     * classes and the graduates together, because graduates are not members within the meaning
     * of the law.
     */
    public static function everyone(): self
    {
        return new self(
            displayName: 'EVERYONE',
            externalId: 'STATUS:everyone',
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
     * The display name is composed once at creation, from the body's prefix and the group's
     * name ({@see customDisplayName}).
     */
    public static function customExternalId(int $groupId): string
    {
        return self::CUSTOM_SOURCE_KEY_PREFIX . $groupId;
    }

    public static function bodyFunctionKey(
        string $foundationHash,
        InstallationFunctions $function,
    ): string {
        return $foundationHash . ':' . $function->value;
    }

    public static function boardFunctionKey(BoardFunctions $function): string
    {
        return self::BOARD_FUNCTION_PREFIX . $function->value;
    }

    public static function boardNumberForYear(int $calendarYear): int
    {
        return $calendarYear - self::FOUNDING_FIRST_YEAR;
    }

    public static function yearForBoardNumber(int $number): int
    {
        return $number + self::FOUNDING_FIRST_YEAR;
    }

    public static function isFixedDerivedName(string $name): bool
    {
        if (
            in_array(
                mb_strtoupper($name),
                [
                    self::formalMembers()->displayName,
                    self::graduates()->displayName,
                    self::everyone()->displayName,
                    self::keyholders()->displayName,
                ],
                true,
            )
        ) {
            return true;
        }

        foreach (
            [
                'BOARD_',
                'MEMBER_',
            ] as $prefix
        ) {
            if (
                str_starts_with(
                    mb_strtoupper($name),
                    $prefix,
                )
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    public static function derivedBodyNames(string $abbr): array
    {
        $names = [
            'BODY_' . $abbr,
            'BODY_' . $abbr . '_Active',
            'BODY_' . $abbr . '_Inactive',
            'BODY_' . $abbr . '_ChairSecretary',
        ];
        foreach (InstallationFunctions::cases() as $function) {
            if ($function->isAdministrative()) {
                continue;
            }

            $names[] = 'BODY_' . $abbr . '_' . $function->name;
        }

        return $names;
    }

    /**
     * The prefix every custom group of a body carries, including the trailing underscore.
     */
    public static function bodyPrefix(string $abbr): string
    {
        return 'BODY_' . $abbr . '_';
    }

    public static function customPrefix(?string $abbr): string
    {
        return null === $abbr
            ? self::UNLINKED_CUSTOM_PREFIX
            : self::bodyPrefix($abbr);
    }

    /**
     * The display name of a custom group: the body's prefix, or the unlinked custom namespace,
     * and the group's name in capitals, so a custom group stays inside a namespace derived
     * groups and native groups do not share.
     */
    public static function customDisplayName(
        ?string $abbr,
        string $name,
    ): string {
        $prefix = self::customPrefix($abbr);
        $name = trim($name);
        if (
            str_starts_with(
                mb_strtoupper($name),
                mb_strtoupper($prefix),
            )
        ) {
            $name = mb_substr(
                $name,
                mb_strlen($prefix),
            );
        }

        return $prefix . mb_strtoupper($name);
    }
}
