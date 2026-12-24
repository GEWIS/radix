<?php

declare(strict_types=1);

namespace App\Service\Scim;

use function array_map;

/**
 * A group as the SCIM client sends it. Members are the SCIM source's own user ids: a local id
 * must never reach the wire, which is why the caller resolves them through the members' SCIM ids
 * before this is built.
 */
final readonly class ScimGroup
{
    public const string SCHEMA = 'urn:ietf:params:scim:schemas:core:2.0:Group';

    /**
     * @param list<string> $memberRemoteIds
     */
    public function __construct(
        public string $displayName,
        public ?string $externalId = null,
        public array $memberRemoteIds = [],
        public ?string $remoteId = null,
    ) {
    }

    /**
     * The shape a member takes in the group payload and in an add/remove operation.
     *
     * @param list<string> $remoteIds
     *
     * @return list<array{value: string}>
     */
    public static function memberObjects(array $remoteIds): array
    {
        return array_map(
            static fn (string $remoteId): array => ['value' => $remoteId],
            $remoteIds,
        );
    }

    /**
     * The full payload as it goes on the wire.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $payload = [
            'schemas' => [self::SCHEMA],
            'displayName' => $this->displayName,
            'members' => self::memberObjects($this->memberRemoteIds),
        ];
        if (null !== $this->externalId) {
            $payload['externalId'] = $this->externalId;
        }

        return $payload;
    }
}
