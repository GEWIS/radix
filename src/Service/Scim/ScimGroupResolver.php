<?php

declare(strict_types=1);

namespace App\Service\Scim;

use App\Entity\Association\AssociationYear;
use App\Entity\Association\BoardMember;
use App\Entity\Association\Body;
use App\Entity\Association\Member;
use App\Entity\Association\SubDecision\Foundation;
use App\Entity\Register\Enums\BoardFunctions;
use App\Entity\Register\Enums\BodyTypes;
use App\Entity\Register\Enums\InstallationFunctions;
use App\Entity\Register\Enums\MembershipTypes;
use App\Entity\User\Enums\ScimGroupStatus;
use App\Entity\User\Group;
use App\Repository\Association\BoardMemberRepository;
use App\Repository\Association\BodyMemberRepository;
use App\Repository\Association\BodyRepository;
use App\Repository\Association\KeyholderRepository;
use App\Repository\Association\MemberRepository;
use DateTimeImmutable;

use function array_unique;
use function array_values;
use function is_numeric;
use function range;
use function str_contains;
use function str_ends_with;
use function str_starts_with;
use function strlen;
use function strrpos;
use function substr;

/**
 * Turns a derived group's source key (a body's foundation hash, a board key or a status key)
 * into the display name, the external identifier, the member numbers and the fields a
 * {@see Group} row carries.
 *
 * A body's membership is its active members while it is active and its members at the abrogation
 * date once abrogated; a fraternity's inactive members are a separate group. A body function
 * group is the current officeholders of one function, and only while the body is active: an
 * abrogated body keeps its membership group alone. A board group is either one association
 * year's board, the board in office or the last six boards together; a status group is the
 * active members of one membership type, or the formal classes together and the active
 * graduates. The mapping is read directly from the projection, so whatever a dispatch or a
 * reconciliation feeds it in, the handler that consumes it sees the same group.
 */
final class ScimGroupResolver
{
    public const string BOARD_CURRENT = 'current';
    public const string BOARD_RECENT = 'recent';

    /**
     * The source key prefix of a board function group; the Plus suffix names the released-but-
     * undischarged group of the same function.
     */
    public const string BOARD_FUNCTION_PREFIX = 'function:';
    public const string BOARD_FUNCTION_PLUS_SUFFIX = ':plus';

    /**
     * The source key suffix of a fraternity's inactive-members group. The group shares the body
     * kind and foundation hash; the suffix distinguishes it from the active body group.
     */
    public const string BODY_INACTIVE_SUFFIX = ':inactive';

    public const string STATUS_MEMBERS = 'members';
    public const string STATUS_GRADUATES = 'graduates';
    public const string STATUS_KEYHOLDERS = 'keyholders';

    public function __construct(
        private readonly BodyRepository $bodyRepository,
        private readonly BodyMemberRepository $bodyMemberRepository,
        private readonly BoardMemberRepository $boardMemberRepository,
        private readonly MemberRepository $memberRepository,
        private readonly KeyholderRepository $keyholderRepository,
    ) {
    }

    /**
     * Resolves any derived group by its source key, so a caller (a dispatch, a reconciliation)
     * treats the group kinds uniformly. Null when the key names a custom group, a shape the sync
     * does not produce, or nothing the projection has.
     */
    public function resolve(
        string $sourceKey,
        ?DateTimeImmutable $on = null,
    ): ?ResolvedScimGroup {
        $link = $this->parseSourceKey(
            $sourceKey,
        );
        if (null === $link) {
            return null;
        }

        return match ($link['kind']) {
            'body' => $this->bodyGroup(
                $link['id'],
            ),
            'body-function' => $this->bodyFunctionGroup(
                $link['id'],
            ),
            'board' => $this->boardGroup(
                $link['id'],
                $on,
            ),
            'status' => $this->statusGroup(
                $link['id'],
            ),
            default => null,
        };
    }

    /**
     * Every derived group source key the projection has, for a full sync or a reconciliation:
     * the bodies (active and abrogated, by foundation hash), the inactive group of a fraternity,
     * every body function of an active body that ever had an officeholder, the board groups and
     * the status groups.
     * The reconciliation walks this so a group that a write never touched is still brought in
     * line.
     *
     * @return list<string>
     */
    public function allSourceKeys(): array
    {
        return [
            ...$this->bodySourceKeys(),
            ...$this->boardSourceKeys(),
            ...$this->statusSourceKeys(),
        ];
    }

    /**
     * The association-wide derived groups: the board groups and the status groups, which the
     * administration's sync page lists read-only. The body groups belong to their body's groups
     * page.
     *
     * @return list<string>
     */
    public function associationWideSourceKeys(): array
    {
        return [
            ...$this->boardSourceKeys(),
            ...$this->statusSourceKeys(),
        ];
    }

    /**
     * The group source keys a body owns: its membership group, its inactive group where the body
     * has one, and (while the body is active) every function it ever used. An abrogated body
     * owns no function groups. A single-body push brings all of them along.
     *
     * @return list<string>
     */
    public function refsForBody(string $foundationHash): array
    {
        $body = $this->bodyRepository->findByFoundationHash($foundationHash);
        if (null === $body) {
            return [];
        }

        $keys = [
            $foundationHash,
        ];
        if ($body->type->allowsInactiveMembers()) {
            $keys[] = $foundationHash . self::BODY_INACTIVE_SUFFIX;
        }

        if (null !== $body->abrogationDate) {
            return $keys;
        }

        foreach ($this->bodyMemberRepository->findFunctionsByBody((int) $body->id) as $function) {
            if ($function->isAdministrative()) {
                continue;
            }

            $keys[] = self::bodyFunctionKey(
                $foundationHash,
                $function,
            );
        }

        return $keys;
    }

    /**
     * The group source keys a member currently belongs to: their bodies and body functions, the
     * board groups their current installation appears in, and their status. A user sync must
     * resync these once the member's SCIM id exists: until it did, the member could not be
     * included in their membership.
     *
     * @return list<string>
     */
    public function refsForMember(int $lidnr): array
    {
        $keys = [];
        $seen = [];
        $add = static function (string $key) use (&$keys, &$seen): void {
            if (isset($seen[$key])) {
                return;
            }

            $seen[$key] = true;
            $keys[] = $key;
        };

        foreach ($this->bodyMemberRepository->findCurrentFunctionRefsForMember($lidnr) as $ref) {
            $hash = $this->foundationHashOfBody($ref['bodyId']);
            if (null === $hash) {
                continue;
            }

            if (InstallationFunctions::InactiveMember === $ref['function']) {
                $add($hash . self::BODY_INACTIVE_SUFFIX);

                continue;
            }

            $add($hash);
            if ($ref['function']->isAdministrative()) {
                continue;
            }

            $add(self::bodyFunctionKey(
                $hash,
                $ref['function'],
            ));
        }

        $member = $this->memberRepository->find($lidnr);

        $boardKeys = [
            self::BOARD_CURRENT,
            self::BOARD_RECENT,
        ];
        $boardYear = $this->boardYearOfMember($member);
        if (null !== $boardYear) {
            $boardKeys[] = (string) $boardYear;
        }

        foreach ($boardKeys as $boardKey) {
            $add($boardKey);
        }

        if (null !== $member) {
            $now = new DateTimeImmutable();
            foreach ($member->getBoardInstallations() as $installation) {
                $functionKey = self::boardFunctionKey($installation->function);
                if ($member->isCurrentBoard($installation)) {
                    $add($functionKey);
                }

                if (
                    !$this->isReleasedButUndischarged(
                        $installation,
                        $now,
                    )
                ) {
                    continue;
                }

                $add($functionKey . self::BOARD_FUNCTION_PLUS_SUFFIX);
            }
        }

        foreach ($this->statusRefsForMember($member) as $statusKey) {
            $add($statusKey);
        }

        return $keys;
    }

    /**
     * A derived group row for the source key, its kind filled in, or null when the key names a
     * custom group or a shape the sync does not produce. The row is not persisted; the caller
     * persists it and the first push fills its SCIM state.
     */
    public function groupFor(
        string $sourceKey,
        string $displayName,
    ): ?Group {
        $link = $this->parseSourceKey(
            $sourceKey,
        );
        if (null === $link) {
            return null;
        }

        $group = new Group($displayName);
        $group->sourceKey = $sourceKey;

        if ('body' === $link['kind']) {
            $this->fillBodyLink(
                $group,
                $link['id'],
            );
        } elseif ('body-function' === $link['kind']) {
            $this->fillBodyFunctionLink(
                $group,
                $link['id'],
            );
        } elseif ('board' === $link['kind']) {
            $this->fillBoardLink(
                $group,
                $link['id'],
            );
        } else {
            $this->fillStatusLink(
                $group,
                $link['id'],
            );
        }

        return $group;
    }

    /**
     * Whether a board installation is in the released-but-not-yet-discharged transition: the
     * same rule {@see \App\Entity\Association\Member::isReleasedButUndischargedSecretary()} applies,
     * generalized to any function.
     */
    private function isReleasedButUndischarged(
        BoardMember $installation,
        DateTimeImmutable $now,
    ): bool {
        $released = $installation->releaseDate;
        $discharged = $installation->dischargeDate;

        return null !== $released
            && $released <= $now
            && (
                null === $discharged
                || $discharged > $now
            );
    }

    /**
     * The kind and identifier of a source key, or null for a custom group's key and for a shape
     * the sync does not produce. The fixed keys are recognised before the body keys: a
     * foundation hash carries letters, digits, hyphens and dots, never a colon, and never
     * matches one of the fixed keys.
     *
     * @return array{kind: string, id: string}|null
     */
    private function parseSourceKey(string $sourceKey): ?array
    {
        if (
            str_starts_with(
                $sourceKey,
                ScimGroupKey::CUSTOM_SOURCE_KEY_PREFIX,
            )
        ) {
            return null;
        }

        if (
            self::BOARD_CURRENT === $sourceKey
            || self::BOARD_RECENT === $sourceKey
        ) {
            return [
                'kind' => 'board',
                'id' => $sourceKey,
            ];
        }

        if (
            str_starts_with(
                $sourceKey,
                self::BOARD_FUNCTION_PREFIX,
            )
        ) {
            return [
                'kind' => 'board',
                'id' => $sourceKey,
            ];
        }

        if (
            is_numeric($sourceKey)
            && (int) $sourceKey >= 1
        ) {
            return [
                'kind' => 'board',
                'id' => $sourceKey,
            ];
        }

        if (null !== ScimGroupStatus::tryFrom($sourceKey)) {
            return [
                'kind' => 'status',
                'id' => $sourceKey,
            ];
        }

        if (
            str_ends_with(
                $sourceKey,
                self::BODY_INACTIVE_SUFFIX,
            )
        ) {
            return [
                'kind' => 'body',
                'id' => $sourceKey,
            ];
        }

        if (
            str_contains(
                $sourceKey,
                ':',
            )
        ) {
            return [
                'kind' => 'body-function',
                'id' => $sourceKey,
            ];
        }

        return [
            'kind' => 'body',
            'id' => $sourceKey,
        ];
    }

    private function fillBodyLink(
        Group $group,
        string $sourceKey,
    ): void {
        if (
            str_ends_with(
                $sourceKey,
                self::BODY_INACTIVE_SUFFIX,
            )
        ) {
            $group->inactiveMembersGroup = true;
            $sourceKey = substr(
                $sourceKey,
                0,
                -strlen(self::BODY_INACTIVE_SUFFIX),
            );
        }

        $group->body = $this->bodyRepository->findByFoundationHash($sourceKey);
    }

    private function fillBodyFunctionLink(
        Group $group,
        string $sourceKey,
    ): void {
        $separator = strrpos(
            $sourceKey,
            ':',
        );
        if (false === $separator) {
            return;
        }

        $group->body = $this->bodyRepository->findByFoundationHash(
            substr(
                $sourceKey,
                0,
                $separator,
            ),
        );
        $group->bodyFunction = InstallationFunctions::tryFrom(
            substr(
                $sourceKey,
                $separator + 1,
            ),
        );
    }

    private function fillBoardLink(
        Group $group,
        string $sourceKey,
    ): void {
        if (
            self::BOARD_CURRENT === $sourceKey
            || self::BOARD_RECENT === $sourceKey
            || str_starts_with(
                $sourceKey,
                self::BOARD_FUNCTION_PREFIX,
            )
        ) {
            $group->boardMarker = $sourceKey;

            return;
        }

        $group->boardYear = (int) $sourceKey + ScimGroupKey::FOUNDING_FIRST_YEAR;
    }

    private function fillStatusLink(
        Group $group,
        string $sourceKey,
    ): void {
        $group->status = ScimGroupStatus::from($sourceKey);
    }

    /**
     * @return list<string>
     */
    private function bodySourceKeys(): array
    {
        $keys = [];
        $bodyRefs = $this->bodyRefs();

        foreach ($bodyRefs as $bodyRef) {
            $keys[] = $bodyRef['hash'];
            if (!$bodyRef['allowsInactive']) {
                continue;
            }

            $keys[] = $bodyRef['hash'] . self::BODY_INACTIVE_SUFFIX;
        }

        foreach ($this->bodyMemberRepository->findAllFunctionRefsByBody() as $bodyId => $functions) {
            $hash = $bodyRefs[$bodyId]['hash'] ?? null;
            if (
                null === $hash
                || $bodyRefs[$bodyId]['abrogated']
            ) {
                continue;
            }

            foreach ($functions as $function) {
                if ($function->isAdministrative()) {
                    continue;
                }

                $keys[] = self::bodyFunctionKey(
                    $hash,
                    $function,
                );
            }
        }

        return $keys;
    }

    /**
     * @return list<string>
     */
    private function boardSourceKeys(): array
    {
        $keys = [
            self::BOARD_CURRENT,
            self::BOARD_RECENT,
        ];
        foreach ($this->boardMemberRepository->findInstallationYears() as $firstYear) {
            $keys[] = (string) ($firstYear - ScimGroupKey::FOUNDING_FIRST_YEAR);
        }

        // Every board function, current and Plus: a function the board never used still gets both
        // groups, so a first installation does not wait for the next full sweep.
        foreach (BoardFunctions::cases() as $function) {
            $keys[] = self::boardFunctionKey($function);
            $keys[] = self::boardFunctionKey($function) . self::BOARD_FUNCTION_PLUS_SUFFIX;
        }

        return $keys;
    }

    /**
     * @return list<string>
     */
    private function statusSourceKeys(): array
    {
        $keys = [];
        foreach (ScimGroupStatus::cases() as $status) {
            $keys[] = $status->value;
        }

        return $keys;
    }

    private function bodyGroup(string $sourceKey): ?ResolvedScimGroup
    {
        if (
            str_ends_with(
                $sourceKey,
                self::BODY_INACTIVE_SUFFIX,
            )
        ) {
            return $this->inactiveBodyGroup(substr(
                $sourceKey,
                0,
                -strlen(self::BODY_INACTIVE_SUFFIX),
            ));
        }

        $body = $this->bodyRepository->findByFoundationHash($sourceKey);
        if (null === $body) {
            return null;
        }

        $key = $this->bodyKey(
            $body,
            $sourceKey,
        );

        $memberLidnrs = null === $body->abrogationDate
            ? $this->bodyMemberRepository->findCurrentMemberLidnrs((int) $body->id)
            : $this->bodyMemberRepository->findMemberLidnrsByDate(
                (int) $body->id,
                $body->abrogationDate,
                null,
                false,
            );

        return new ResolvedScimGroup(
            displayName: $key->displayName,
            externalId: $key->externalId,
            memberLidnrs: $memberLidnrs,
        );
    }

    /**
     * A fraternity's inactive members. Only a fraternity's type allows inactive members; every
     * other body type resolves to no group, and a remote object that stops resolving is left
     * for the reconciliation to report.
     */
    private function inactiveBodyGroup(string $foundationHash): ?ResolvedScimGroup
    {
        $body = $this->bodyRepository->findByFoundationHash($foundationHash);
        if (
            null === $body
            || !$body->type->allowsInactiveMembers()
        ) {
            return null;
        }

        $abrogationYear = null === $body->abrogationDate
            ? null
            : (int) $body->abrogationDate->format('Y');
        $key = ScimGroupKey::inactiveBody(
            $body->abbr,
            $foundationHash,
            $abrogationYear,
        );

        $memberLidnrs = null === $body->abrogationDate
            ? $this->bodyMemberRepository->findCurrentMemberLidnrs(
                (int) $body->id,
                InstallationFunctions::InactiveMember,
                true,
            )
            : $this->bodyMemberRepository->findMemberLidnrsByDate(
                (int) $body->id,
                $body->abrogationDate,
                InstallationFunctions::InactiveMember,
                true,
            );

        return new ResolvedScimGroup(
            displayName: $key->displayName,
            externalId: $key->externalId,
            memberLidnrs: $memberLidnrs,
        );
    }

    /**
     * The current officeholders of one function within a body. The source key is the body's
     * foundation hash followed by the function's Dutch value. An abrogated body has no function
     * groups, so a function key of an abrogated body resolves to no group.
     */
    private function bodyFunctionGroup(string $sourceKey): ?ResolvedScimGroup
    {
        $separator = strrpos(
            $sourceKey,
            ':',
        );
        if (false === $separator) {
            return null;
        }

        $foundationHash = substr(
            $sourceKey,
            0,
            $separator,
        );
        $function = InstallationFunctions::tryFrom(substr($sourceKey, $separator + 1));
        if (
            null === $function
            || $function->isAdministrative()
        ) {
            return null;
        }

        $body = $this->bodyRepository->findByFoundationHash($foundationHash);
        if (
            null === $body
            || null !== $body->abrogationDate
        ) {
            return null;
        }

        $key = ScimGroupKey::bodyFunction(
            $body->abbr,
            $foundationHash,
            $function,
        );

        $memberLidnrs = $this->bodyMemberRepository->findCurrentMemberLidnrs(
            (int) $body->id,
            $function,
        );

        return new ResolvedScimGroup(
            displayName: $key->displayName,
            externalId: $key->externalId,
            memberLidnrs: $memberLidnrs,
        );
    }

    private function boardGroup(
        string $boardKey,
        ?DateTimeImmutable $on,
    ): ?ResolvedScimGroup {
        if (null === $on) {
            $on = new DateTimeImmutable();
        }

        if (self::BOARD_CURRENT === $boardKey) {
            $key = ScimGroupKey::currentBoard();

            return new ResolvedScimGroup(
                displayName: $key->displayName,
                externalId: $key->externalId,
                memberLidnrs: $this->boardMemberRepository->findMembersByDate($on),
            );
        }

        if (self::BOARD_RECENT === $boardKey) {
            $key = ScimGroupKey::recentBoards();
            $memberLidnrs = [];
            foreach ($this->recentYears(AssociationYear::fromDate($on)->getYear()) as $firstYear) {
                $memberLidnrs = [
                    ...$memberLidnrs,
                    ...$this->boardMemberRepository->findMembersOfAssociationYear($firstYear),
                ];
            }

            return new ResolvedScimGroup(
                displayName: $key->displayName,
                externalId: $key->externalId,
                memberLidnrs: array_values(array_unique($memberLidnrs)),
            );
        }

        if (
            str_starts_with(
                $boardKey,
                self::BOARD_FUNCTION_PREFIX,
            )
        ) {
            return $this->boardFunctionGroup(
                $boardKey,
                $on,
            );
        }

        if (
            !is_numeric($boardKey)
            || (int) $boardKey < 1
        ) {
            return null;
        }

        $firstYear = (int) $boardKey + ScimGroupKey::FOUNDING_FIRST_YEAR;
        $key = ScimGroupKey::boardYear(AssociationYear::fromYear($firstYear));

        return new ResolvedScimGroup(
            displayName: $key->displayName,
            externalId: $key->externalId,
            memberLidnrs: $this->boardMemberRepository->findMembersOfAssociationYear($firstYear),
        );
    }

    private function boardFunctionGroup(
        string $boardKey,
        DateTimeImmutable $on,
    ): ?ResolvedScimGroup {
        $name = substr(
            $boardKey,
            strlen(self::BOARD_FUNCTION_PREFIX),
        );
        $plus = str_ends_with(
            $name,
            self::BOARD_FUNCTION_PLUS_SUFFIX,
        );
        if ($plus) {
            $name = substr(
                $name,
                0,
                -strlen(self::BOARD_FUNCTION_PLUS_SUFFIX),
            );
        }

        // The source key carries the function's Dutch value, which is what the decisions write.
        $function = BoardFunctions::tryFrom($name);
        if (null === $function) {
            return null;
        }

        $key = ScimGroupKey::boardFunction(
            $function,
            $plus,
        );

        return new ResolvedScimGroup(
            displayName: $key->displayName,
            externalId: $key->externalId,
            memberLidnrs: $plus
                ? $this->boardMemberRepository->findReleasedButUndischargedLidnrsByFunction(
                    $function,
                    $on,
                )
                : $this->boardMemberRepository->findCurrentLidnrsByFunction(
                    $function,
                    $on,
                ),
        );
    }

    /**
     * The source key of a body function group. The foundation hash names the body and the
     * function's Dutch value is the stable identity the decisions carry.
     */
    public static function bodyFunctionKey(
        string $foundationHash,
        InstallationFunctions $function,
    ): string {
        return $foundationHash . ':' . $function->value;
    }

    /**
     * The source key of a board function group. The function's Dutch value is the stable identity
     * the decisions carry; the display name and external id render the English case name.
     */
    public static function boardFunctionKey(BoardFunctions $function): string
    {
        return self::BOARD_FUNCTION_PREFIX . $function->value;
    }

    private function statusGroup(string $statusId): ?ResolvedScimGroup
    {
        $status = ScimGroupStatus::tryFrom($statusId);
        if (null === $status) {
            return null;
        }

        $memberLidnrs = match ($status) {
            ScimGroupStatus::Members => $this->activeFormalMembers(),
            ScimGroupStatus::Graduates => $this->memberRepository->findActiveLidnrsByType(MembershipTypes::Graduate),
            ScimGroupStatus::Keyholders => $this->keyholderRepository->findCurrentLidnrs(),
            default => $this->memberRepository->findActiveLidnrsByType($status->membershipType()),
        };

        $key = match ($status) {
            ScimGroupStatus::Members => ScimGroupKey::formalMembers(),
            ScimGroupStatus::Graduates => ScimGroupKey::graduates(),
            ScimGroupStatus::Keyholders => ScimGroupKey::keyholders(),
            default => ScimGroupKey::status($status->value),
        };

        return new ResolvedScimGroup(
            displayName: $key->displayName,
            externalId: $key->externalId,
            memberLidnrs: $memberLidnrs,
        );
    }

    /**
     * The status groups a member can belong to: every type group, the formal-members and
     * graduates groups, and the keyholders group while the member is a keyholder. Every type
     * group is returned on purpose: after a type change the old group has to be reconciled too,
     * and the membership handler computes that group's current membership from the projection.
     *
     * @return list<string>
     */
    private function statusRefsForMember(
        ?Member $member,
    ): array {
        if (null === $member) {
            return [];
        }

        $keys = [];
        foreach (ScimGroupStatus::cases() as $status) {
            $keys[] = $status->value;
        }

        if ($member->isKeyholder()) {
            $keys[] = self::STATUS_KEYHOLDERS;
        }

        return $keys;
    }

    /**
     * Every body in the projection, with the foundation hash, whether its type allows inactive
     * members, and whether it is abrogated. A body that no recent write touched can still have
     * a group on the source, which is why the reconciliation walks this complete set.
     *
     * @return array<int, array{hash: string, allowsInactive: bool, abrogated: bool}>
     */
    private function bodyRefs(): array
    {
        $rows = $this->bodyRepository->createQueryBuilder('o')
            ->select(
                'o.id AS id',
                'o.type AS type',
                'o.abrogationDate AS abrogationDate',
                'f.meeting_type AS meetingType',
                'f.meeting_number AS meetingNumber',
                'f.decision_point AS decisionPoint',
                'f.decision_number AS decisionNumber',
                'f.sequence AS sequence',
            )
            ->join(
                'o.foundation',
                'f',
            )
            ->getQuery()
            ->getScalarResult();

        $refs = [];
        foreach ($rows as $row) {
            $refs[(int) $row['id']] = [
                'hash' => Foundation::hashFor(
                    (string) $row['meetingType'],
                    (int) $row['meetingNumber'],
                    (int) $row['decisionPoint'],
                    (int) $row['decisionNumber'],
                    (int) $row['sequence'],
                ),
                'allowsInactive' => BodyTypes::from((string) $row['type'])->allowsInactiveMembers(),
                'abrogated' => null !== $row['abrogationDate'],
            ];
        }

        return $refs;
    }

    /**
     * @return list<int> the lidnrs of the active ordinary, external and honorary members
     */
    private function activeFormalMembers(): array
    {
        $lidnrs = [];
        foreach (
            [
                MembershipTypes::Ordinary,
                MembershipTypes::External,
                MembershipTypes::Honorary,
            ] as $type
        ) {
            $lidnrs = [
                ...$lidnrs,
                ...$this->memberRepository->findActiveLidnrsByType($type),
            ];
        }

        return array_values(array_unique($lidnrs));
    }

    private function foundationHashOfBody(int $bodyId): ?string
    {
        $body = $this->bodyRepository->find($bodyId);
        if (
            null === $body
            || null === $body->foundation
        ) {
            return null;
        }

        return $body->foundation->getHash();
    }

    /**
     * The association-year index of the member's current board installation, or null when the
     * member is not on the board.
     */
    private function boardYearOfMember(
        ?Member $member,
    ): ?int {
        if (null === $member) {
            return null;
        }

        foreach ($member->getBoardInstallations() as $boardInstall) {
            if (!$member->isCurrentBoard($boardInstall)) {
                continue;
            }

            return AssociationYear::fromDate($boardInstall->installDate)->getYear() - ScimGroupKey::FOUNDING_FIRST_YEAR;
        }

        return null;
    }

    /**
     * @return list<int> the association years of the last six boards, oldest first
     */
    private function recentYears(int $currentFirstYear): array
    {
        return array_values(range(
            $currentFirstYear - 5,
            $currentFirstYear,
        ));
    }

    private function bodyKey(
        Body $body,
        string $foundationHash,
    ): ScimGroupKey {
        if (null === $body->abrogationDate) {
            return ScimGroupKey::activeBody(
                $body->abbr,
                $foundationHash,
            );
        }

        return ScimGroupKey::abrogatedBody(
            $body->abbr,
            $foundationHash,
            (int) $body->abrogationDate->format('Y'),
        );
    }
}
