<?php

declare(strict_types=1);

namespace App\Service\Scim;

use App\Entity\Association\Body;
use App\Entity\User\Enums\ScimGroupStatus;
use App\Entity\User\Group;
use App\Repository\Association\BodyRepository;

use function is_numeric;
use function mb_strtoupper;
use function str_contains;
use function str_ends_with;
use function str_starts_with;
use function strlen;
use function strrpos;
use function substr;

/**
 * The one place that owns what a group is called and how its local row links back to the
 * register: derived names and prefixes, custom external ids, the source-key grammar and the
 * validation that keeps a custom group out of the derived namespace.
 */
final readonly class ScimGroupCatalog
{
    public function __construct(
        private BodyRepository $bodyRepository,
    ) {
    }

    /**
     * Whether a name belongs to a group the sync derives from the register.
     */
    public function isDerivedName(string $name): bool
    {
        if (ScimGroupKey::isFixedDerivedName($name)) {
            return true;
        }

        $upper = mb_strtoupper($name);
        if (
            !str_starts_with(
                $upper,
                'BODY_',
            )
        ) {
            return false;
        }

        foreach ($this->bodyRepository->findAllForSyncSelect() as $body) {
            foreach (ScimGroupKey::derivedBodyNames($body->abbr) as $derivedName) {
                if ($upper === mb_strtoupper($derivedName)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether a custom group may not use this name. The body prefix is reserved for body
     * groups, derived and custom, so an association-wide group cannot use it either.
     */
    public function isReservedForCustomGroup(
        string $name,
        ?Body $body,
    ): bool {
        if ($this->isDerivedName($name)) {
            return true;
        }

        return null === $body
            && str_starts_with(
                mb_strtoupper($name),
                'BODY_',
            );
    }

    /**
     * A derived group row for the source key, with its body linked for body groups, or null when
     * the key names a custom group or a shape the sync does not produce. The row is not persisted;
     * the caller persists it and the first push fills its SCIM state.
     */
    public function groupFor(
        string $sourceKey,
        string $displayName,
    ): ?Group {
        $link = $this->parseSourceKey($sourceKey);
        if (null === $link) {
            return null;
        }

        $group = new Group($displayName);
        $group->sourceKey = $sourceKey;

        if ('body-function' === $link['kind']) {
            $this->fillBodyFunctionLink(
                $group,
                $link['id'],
            );
        } elseif (
            str_starts_with(
                $link['kind'],
                'body',
            )
        ) {
            $group->body = $this->bodyRepository->findByFoundationHash(
                $link['id'],
            );
        }

        if (
            null !== $group->body
            && $group->body->isAbrogated()
        ) {
            return null;
        }

        return $group;
    }

    /**
     * The kind and identifier of a source key, or null for a custom group's key and for a shape
     * the sync does not produce. The fixed keys are recognised before the body keys: a
     * foundation hash contains letters, digits, hyphens and dots, never a colon, and never
     * matches one of the fixed keys.
     *
     * @return array{kind: string, id: string}|null
     */
    public function parseSourceKey(string $sourceKey): ?array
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
            ScimGroupKey::BOARD_CURRENT === $sourceKey
            || ScimGroupKey::BOARD_RECENT === $sourceKey
        ) {
            return [
                'kind' => 'board',
                'id' => $sourceKey,
            ];
        }

        if (
            str_starts_with(
                $sourceKey,
                ScimGroupKey::BOARD_FUNCTION_PREFIX,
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

        foreach (
            [
                ScimGroupKey::BODY_ACTIVE_SUFFIX => 'body-active',
                ScimGroupKey::BODY_INACTIVE_SUFFIX => 'body-inactive',
                ScimGroupKey::BODY_CHAIR_SECRETARY_SUFFIX => 'body-chair-secretary',
            ] as $suffix => $kind
        ) {
            if (
                !str_ends_with(
                    $sourceKey,
                    $suffix,
                )
            ) {
                continue;
            }

            return [
                'kind' => $kind,
                'id' => substr(
                    $sourceKey,
                    0,
                    -strlen($suffix),
                ),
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
    }
}
