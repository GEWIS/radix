<?php

declare(strict_types=1);

namespace App\Service\Scim;

use App\Entity\Association\AssociationYear;
use App\Entity\Association\BoardMember;
use App\Entity\Register\Enums\BoardFunctions;
use App\Entity\Register\Enums\InstallationFunctions;
use App\Entity\Register\Enums\MembershipTypes;
use App\Entity\User\Enums\ScimGroupStatus;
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
use function str_ends_with;
use function str_starts_with;
use function strlen;
use function strrpos;
use function substr;

/**
 * Turns a derived group's source key (a body's foundation hash, a board key or a status key)
 * into the display name, the external identifier, the member numbers and the fields a
 * {@see Group} row has.
 *
 * A body's top-level group has its current members; for a fraternity that is the active and
 * inactive members together, with separate groups for each. Every body also has a group with the
 * chair and secretary together. An abrogated body has no groups. A body function group is the
 * current officeholders of one function, and only while the body is active. A board group is
 * either one association year's board, the board in office or the last six boards together; a
 * status group is everyone with a current membership or graduate status, the formal classes
 * together, the graduates together, the active members of one formal membership type, or the
 * keyholders. The mapping is read directly from the projection, so every dispatch and
 * reconciliation produces the same group.
 */
final class ScimGroupResolver
{
    public function __construct(
        private readonly BodyRepository $bodyRepository,
        private readonly BodyMemberRepository $bodyMemberRepository,
        private readonly BoardMemberRepository $boardMemberRepository,
        private readonly MemberRepository $memberRepository,
        private readonly KeyholderRepository $keyholderRepository,
        private readonly ScimGroupCatalog $catalog,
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
        $group = $this->groupFor(
            $sourceKey,
            $on,
            true,
        );
        if (null === $group) {
            return null;
        }

        return new ResolvedScimGroup(
            displayName: $group['key']->displayName,
            externalId: $group['key']->externalId,
            memberLidnrs: $group['members'],
        );
    }

    /**
     * Every derived group source key the projection has, for a full sync or a reconciliation:
     * the active bodies by foundation hash, the active and inactive groups of a fraternity, the
     * chair-secretary group of every body, every body function of an active body that ever had an
     * officeholder, the board groups and the status groups.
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
     * The group source keys a body owns: its own group, its chair-secretary group, its active and
     * inactive groups where the body has them, and every function it ever used. An abrogated body
     * owns no groups. A single-body push brings all of them along.
     *
     * @return list<string>
     */
    public function refsForBody(string $foundationHash): array
    {
        $body = $this->bodyRepository->findByFoundationHash($foundationHash);
        if (
            null === $body
            || $body->isAbrogated()
        ) {
            return [];
        }

        $keys = [
            $foundationHash,
        ];
        if ($body->type->allowsInactiveMembers()) {
            $keys[] = $foundationHash . ScimGroupKey::BODY_ACTIVE_SUFFIX;
            $keys[] = $foundationHash . ScimGroupKey::BODY_INACTIVE_SUFFIX;
        }

        $keys[] = $foundationHash . ScimGroupKey::BODY_CHAIR_SECRETARY_SUFFIX;

        foreach ($this->bodyMemberRepository->findFunctionsByBody((int) $body->id) as $function) {
            if ($function->isAdministrative()) {
                continue;
            }

            $keys[] = ScimGroupKey::bodyFunctionKey(
                $foundationHash,
                $function,
            );
        }

        return $keys;
    }

    /**
     * The candidate group source keys for a member: their bodies and body functions, every
     * board group their installations touch, and every status group. The set deliberately
     * includes groups the member no longer belongs to, so a state change resyncs them too.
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

        $hashes = $this->bodyRepository->findFoundationHashes();
        foreach ($this->bodyMemberRepository->findAllFunctionRefsForMember($lidnr) as $ref) {
            $hash = $hashes[$ref['bodyId']] ?? null;
            if (null === $hash) {
                continue;
            }

            $add($hash);
            if (InstallationFunctions::InactiveMember === $ref['function']) {
                $add($hash . ScimGroupKey::BODY_INACTIVE_SUFFIX);

                continue;
            }

            $add($hash . ScimGroupKey::BODY_ACTIVE_SUFFIX);
            if ($ref['function']->isAdministrative()) {
                continue;
            }

            $add(ScimGroupKey::bodyFunctionKey(
                $hash,
                $ref['function'],
            ));
            if (
                InstallationFunctions::Chair !== $ref['function']
                && InstallationFunctions::Secretary !== $ref['function']
            ) {
                continue;
            }

            $add($hash . ScimGroupKey::BODY_CHAIR_SECRETARY_SUFFIX);
        }

        $member = $this->memberRepository->find($lidnr);

        foreach (
            [
                ScimGroupKey::BOARD_CURRENT,
                ScimGroupKey::BOARD_RECENT,
            ] as $boardKey
        ) {
            $add($boardKey);
        }

        if (null !== $member) {
            $now = new DateTimeImmutable();
            foreach ($member->getBoardInstallations() as $installation) {
                $add((string) ScimGroupKey::boardNumberForYear(
                    AssociationYear::fromDate($installation->installDate)->getYear(),
                ));

                $functionKey = ScimGroupKey::boardFunctionKey($installation->function);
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

                $add($functionKey . ScimGroupKey::BOARD_FUNCTION_PLUS_SUFFIX);
            }

            foreach (ScimGroupStatus::cases() as $status) {
                $add($status->value);
            }
        }

        return $keys;
    }

    /**
     * The display name a derived source key resolves to without reading its members: group lists
     * and candidate pickers show names, and resolving the membership for each costs queries and
     * time they do not need.
     */
    public function displayName(string $sourceKey): ?string
    {
        $group = $this->groupFor(
            $sourceKey,
            null,
            false,
        );

        return null === $group
            ? null
            : $group['key']->displayName;
    }

    /**
     * The external identifier of a derived source key, without resolving its members. The
     * reconciliation's orphan check needs only identifiers; resolving membership for every
     * derived group there is a large, pointless database scan at scale.
     */
    public function externalId(string $sourceKey): ?string
    {
        $link = $this->catalog->parseSourceKey($sourceKey);
        if (null === $link) {
            return null;
        }

        if ('body' === $link['kind']) {
            return 'BODY:' . $link['id'];
        }

        if ('body-active' === $link['kind']) {
            return 'BODY:' . $link['id'] . ScimGroupKey::BODY_ACTIVE_SUFFIX;
        }

        if ('body-inactive' === $link['kind']) {
            return 'BODY:' . $link['id'] . ScimGroupKey::BODY_INACTIVE_SUFFIX;
        }

        if ('body-chair-secretary' === $link['kind']) {
            return 'BODY:' . $link['id'] . ScimGroupKey::BODY_CHAIR_SECRETARY_SUFFIX;
        }

        if ('body-function' === $link['kind']) {
            return 'BODY:' . $link['id'];
        }

        $group = $this->groupFor(
            $sourceKey,
            null,
            false,
        );

        return null === $group
            ? null
            : $group['key']->externalId;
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
     * @return list<string>
     */
    private function bodySourceKeys(): array
    {
        $keys = [];
        $bodyRefs = $this->bodyRefs();

        foreach ($bodyRefs as $bodyRef) {
            $keys[] = $bodyRef['hash'];
            if ($bodyRef['allowsInactive']) {
                $keys[] = $bodyRef['hash'] . ScimGroupKey::BODY_ACTIVE_SUFFIX;
                $keys[] = $bodyRef['hash'] . ScimGroupKey::BODY_INACTIVE_SUFFIX;
            }

            $keys[] = $bodyRef['hash'] . ScimGroupKey::BODY_CHAIR_SECRETARY_SUFFIX;
        }

        foreach ($this->bodyMemberRepository->findAllFunctionRefsByBody() as $bodyId => $functions) {
            $hash = $bodyRefs[$bodyId]['hash'] ?? null;
            if (null === $hash) {
                continue;
            }

            foreach ($functions as $function) {
                if ($function->isAdministrative()) {
                    continue;
                }

                $keys[] = ScimGroupKey::bodyFunctionKey(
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
            ScimGroupKey::BOARD_CURRENT,
            ScimGroupKey::BOARD_RECENT,
        ];
        foreach ($this->boardMemberRepository->findInstallationYears() as $firstYear) {
            $keys[] = (string) ScimGroupKey::boardNumberForYear($firstYear);
        }

        foreach ($this->boardMemberRepository->findInstallationFunctions() as $function) {
            $keys[] = ScimGroupKey::boardFunctionKey($function);
            $keys[] = ScimGroupKey::boardFunctionKey($function) . ScimGroupKey::BOARD_FUNCTION_PLUS_SUFFIX;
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

    /**
     * @return array{key: ScimGroupKey, members: list<int>}|null
     */
    private function groupFor(
        string $sourceKey,
        ?DateTimeImmutable $on,
        bool $withMembers,
    ): ?array {
        $link = $this->catalog->parseSourceKey($sourceKey);
        if (null === $link) {
            return null;
        }

        return match ($link['kind']) {
            'body' => $this->bodyGroup(
                $link['id'],
                null,
                $withMembers,
            ),
            'body-active' => $this->bodyGroup(
                $link['id'],
                ScimGroupKey::BODY_ACTIVE_MARKER,
                $withMembers,
            ),
            'body-inactive' => $this->bodyGroup(
                $link['id'],
                ScimGroupKey::BODY_INACTIVE_MARKER,
                $withMembers,
            ),
            'body-chair-secretary' => $this->bodyGroup(
                $link['id'],
                ScimGroupKey::BODY_CHAIR_SECRETARY_MARKER,
                $withMembers,
            ),
            'body-function' => $this->bodyFunctionGroup(
                $link['id'],
                $withMembers,
            ),
            'board' => $this->boardGroup(
                $link['id'],
                $on,
                $withMembers,
            ),
            'status' => $this->statusGroup(
                $link['id'],
                $withMembers,
            ),
            default => null,
        };
    }

    /**
     * @return array{key: ScimGroupKey, members: list<int>}|null
     */
    private function bodyGroup(
        string $foundationHash,
        ?string $marker,
        bool $withMembers,
    ): ?array {
        $body = $this->bodyRepository->findByFoundationHash($foundationHash);
        if (
            null === $body
            || $body->isAbrogated()
        ) {
            return null;
        }

        if (
            ScimGroupKey::BODY_ACTIVE_MARKER === $marker
            || ScimGroupKey::BODY_INACTIVE_MARKER === $marker
        ) {
            if (!$body->type->allowsInactiveMembers()) {
                return null;
            }

            $inactive = ScimGroupKey::BODY_INACTIVE_MARKER === $marker;

            return [
                'key' => $inactive
                    ? ScimGroupKey::inactiveBody(
                        $body->abbr,
                        $foundationHash,
                    )
                    : ScimGroupKey::activeBody(
                        $body->abbr,
                        $foundationHash,
                    ),
                'members' => $withMembers
                    ? $this->bodyMemberRepository->findCurrentMemberLidnrs(
                        (int) $body->id,
                        $inactive ? InstallationFunctions::InactiveMember : null,
                        $inactive,
                    )
                    : [],
            ];
        }

        if (ScimGroupKey::BODY_CHAIR_SECRETARY_MARKER === $marker) {
            $members = [];
            if ($withMembers) {
                $members = array_values(array_unique([
                    ...$this->bodyMemberRepository->findCurrentMemberLidnrs(
                        (int) $body->id,
                        InstallationFunctions::Chair,
                    ),
                    ...$this->bodyMemberRepository->findCurrentMemberLidnrs(
                        (int) $body->id,
                        InstallationFunctions::Secretary,
                    ),
                ]));
            }

            return [
                'key' => ScimGroupKey::bodyChairSecretary(
                    $body->abbr,
                    $foundationHash,
                ),
                'members' => $members,
            ];
        }

        if (null !== $marker) {
            return null;
        }

        $members = [];
        if ($withMembers) {
            $members = $this->bodyMemberRepository->findCurrentMemberLidnrs(
                (int) $body->id,
                null,
                $body->type->allowsInactiveMembers(),
            );
        }

        return [
            'key' => ScimGroupKey::body(
                $body->abbr,
                $foundationHash,
            ),
            'members' => $members,
        ];
    }

    /**
     * @return array{key: ScimGroupKey, members: list<int>}|null
     */
    private function bodyFunctionGroup(
        string $sourceKey,
        bool $withMembers,
    ): ?array {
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
            || $body->isAbrogated()
        ) {
            return null;
        }

        return [
            'key' => ScimGroupKey::bodyFunction(
                $body->abbr,
                $foundationHash,
                $function,
            ),
            'members' => $withMembers
                ? $this->bodyMemberRepository->findCurrentMemberLidnrs(
                    (int) $body->id,
                    $function,
                )
                : [],
        ];
    }

    /**
     * @return array{key: ScimGroupKey, members: list<int>}|null
     */
    private function boardGroup(
        string $boardKey,
        ?DateTimeImmutable $on,
        bool $withMembers,
    ): ?array {
        if (ScimGroupKey::BOARD_CURRENT === $boardKey) {
            return [
                'key' => ScimGroupKey::currentBoard(),
                'members' => $withMembers
                    ? $this->boardMemberRepository->findMembersByDate($on ?? new DateTimeImmutable())
                    : [],
            ];
        }

        if (ScimGroupKey::BOARD_RECENT === $boardKey) {
            $members = [];
            if ($withMembers) {
                $date = $on ?? new DateTimeImmutable();
                foreach ($this->recentYears(AssociationYear::fromDate($date)->getYear()) as $firstYear) {
                    $members = [
                        ...$members,
                        ...$this->boardMemberRepository->findMembersOfAssociationYear($firstYear),
                    ];
                }

                $members = array_values(array_unique($members));
            }

            return [
                'key' => ScimGroupKey::recentBoards(),
                'members' => $members,
            ];
        }

        if (
            str_starts_with(
                $boardKey,
                ScimGroupKey::BOARD_FUNCTION_PREFIX,
            )
        ) {
            return $this->boardFunctionGroup(
                $boardKey,
                $on,
                $withMembers,
            );
        }

        if (
            !is_numeric($boardKey)
            || (int) $boardKey < 1
        ) {
            return null;
        }

        $firstYear = ScimGroupKey::yearForBoardNumber((int) $boardKey);

        return [
            'key' => ScimGroupKey::boardYear(AssociationYear::fromYear($firstYear)),
            'members' => $withMembers
                ? $this->boardMemberRepository->findMembersOfAssociationYear($firstYear)
                : [],
        ];
    }

    /**
     * @return array{key: ScimGroupKey, members: list<int>}|null
     */
    private function boardFunctionGroup(
        string $boardKey,
        ?DateTimeImmutable $on,
        bool $withMembers,
    ): ?array {
        $name = substr(
            $boardKey,
            strlen(ScimGroupKey::BOARD_FUNCTION_PREFIX),
        );
        $plus = str_ends_with(
            $name,
            ScimGroupKey::BOARD_FUNCTION_PLUS_SUFFIX,
        );
        if ($plus) {
            $name = substr(
                $name,
                0,
                -strlen(ScimGroupKey::BOARD_FUNCTION_PLUS_SUFFIX),
            );
        }

        $function = BoardFunctions::tryFrom($name);
        if (null === $function) {
            return null;
        }

        $members = [];
        if ($withMembers) {
            $date = $on ?? new DateTimeImmutable();
            $members = $plus
                ? $this->boardMemberRepository->findReleasedButUndischargedLidnrsByFunction(
                    $function,
                    $date,
                )
                : $this->boardMemberRepository->findCurrentLidnrsByFunction(
                    $function,
                    $date,
                );
        }

        return [
            'key' => ScimGroupKey::boardFunction(
                $function,
                $plus,
            ),
            'members' => $members,
        ];
    }

    /**
     * @return array{key: ScimGroupKey, members: list<int>}|null
     */
    private function statusGroup(
        string $statusId,
        bool $withMembers,
    ): ?array {
        $status = ScimGroupStatus::tryFrom($statusId);
        if (null === $status) {
            return null;
        }

        $members = [];
        if ($withMembers) {
            $members = match ($status) {
                ScimGroupStatus::Everyone => $this->memberRepository->findActiveLidnrsByType(null),
                ScimGroupStatus::Members => $this->activeFormalMembers(),
                ScimGroupStatus::Graduates => $this->memberRepository->findActiveLidnrsByType(
                    MembershipTypes::Graduate,
                ),
                ScimGroupStatus::Keyholders => $this->keyholderRepository->findCurrentLidnrs(),
                default => $this->memberRepository->findActiveLidnrsByType(
                    $status->membershipType(),
                ),
            };
        }

        $key = match ($status) {
            ScimGroupStatus::Everyone => ScimGroupKey::everyone(),
            ScimGroupStatus::Members => ScimGroupKey::formalMembers(),
            ScimGroupStatus::Graduates => ScimGroupKey::graduates(),
            ScimGroupStatus::Keyholders => ScimGroupKey::keyholders(),
            default => ScimGroupKey::status($status->value),
        };

        return [
            'key' => $key,
            'members' => $members,
        ];
    }

    /**
     * The active bodies in the projection, with the foundation hash and whether the type
     * allows inactive members. A body that no recent write touched can still have a group on
     * the source, which is why the reconciliation walks this complete set.
     *
     * @return array<int, array{hash: string, allowsInactive: bool}>
     */
    private function bodyRefs(): array
    {
        $refs = [];
        foreach ($this->bodyRepository->findAllForSyncSelect() as $body) {
            $refs[(int) $body->id] = [
                'hash' => $body->foundation->getHash(),
                'allowsInactive' => $body->type->allowsInactiveMembers(),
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
}
