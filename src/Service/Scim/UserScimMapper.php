<?php

declare(strict_types=1);

namespace App\Service\Scim;

use function preg_match;
use function trim;

/**
 * Maps a local member to the SCIM user it becomes. Pure: the same input always yields the same
 * user, and nothing here touches an entity manager.
 */
final readonly class UserScimMapper
{
    /**
     * The user-name scheme the sync's own accounts follow: `m` plus the member number. The
     * prefix keeps every pushed name clear of the Authentik's own users, which the source would
     * otherwise adopt and rewrite.
     */
    public const string USER_NAME_PATTERN = '/^m(\d+)$/';

    public function __construct(
        private readonly string $memberEmailDomain,
    ) {
    }

    public static function userNameFor(int|string $lidnr): string
    {
        return 'm' . $lidnr;
    }

    /**
     * Whether a user name follows the sync's own scheme, and the sync may therefore touch it.
     */
    public static function isSyncUserName(string $userName): bool
    {
        return null !== self::lidnrForUserName($userName);
    }

    public static function lidnrForUserName(string $userName): ?int
    {
        if (
            1 !== preg_match(
                self::USER_NAME_PATTERN,
                $userName,
                $matches,
            )
        ) {
            return null;
        }

        return (int) $matches[1];
    }

    public function map(UserScimSource $source): ScimUser
    {
        // Two addresses: the alias is primary because the legacy systems look members up by it,
        // and only active members have an inbox there; the private address travels as `home`,
        // which the source stores on the user so the recovery flow can send the reset to it.
        $emails = [
            new ScimEmail(
                'm' . $source->lidnr . '@' . $this->memberEmailDomain,
                primary: true,
                type: 'work',
            ),
        ];
        if (
            null !== $source->email
            && '' !== $source->email
        ) {
            $emails[] = new ScimEmail(
                $source->email,
                primary: false,
                type: 'home',
            );
        }

        return new ScimUser(
            userName: self::userNameFor($source->lidnr),
            externalId: $source->lidnr,
            givenName: $source->firstName,
            familyName: $source->lastName,
            formattedName: trim($source->firstName . ' ' . $source->lastName),
            emails: $emails,
            active: $source->active,
        );
    }
}
