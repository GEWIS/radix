<?php

declare(strict_types=1);

namespace App\Tests\Service\Scim;

use App\Service\Scim\UserScimMapper;
use App\Service\Scim\UserScimSource;
use PHPUnit\Framework\TestCase;

/**
 * The mapper is where the conventions live: the `m` prefix that keeps pushed names clear of the
 * Authentik's own users, the member number as externalId, the association alias as the primary
 * email and the member's private address as the `home` email. Every one of them is pinned here
 * rather than assumed by the tests that use the mapper.
 */
final class UserScimMapperTest extends TestCase
{
    private const string DOMAIN = 'test.gewis.nl';

    public function testMapsTheMemberToTheScimUser(): void
    {
        $mapped = $this->mapper()->map(new UserScimSource(
            lidnr: '8000',
            firstName: 'Jan',
            lastName: 'de Vries',
            email: 'jan.de.vries@example.org',
            active: true,
        ));

        self::assertSame(
            'm8000',
            $mapped->userName,
        );
        self::assertSame(
            '8000',
            $mapped->externalId,
        );
        self::assertSame(
            'Jan',
            $mapped->givenName,
        );
        self::assertSame(
            'de Vries',
            $mapped->familyName,
        );
        self::assertSame(
            'Jan de Vries',
            $mapped->formattedName,
        );
        self::assertTrue($mapped->active);
        self::assertNull($mapped->remoteId);
    }

    public function testTheAliasIsThePrimaryEmailAndThePrivateAddressRidesAlong(): void
    {
        $mapped = $this->mapper()->map(new UserScimSource(
            lidnr: '8000',
            firstName: 'Jan',
            lastName: 'de Vries',
            email: 'jan.de.vries@example.org',
        ));

        self::assertCount(
            2,
            $mapped->emails,
        );
        self::assertSame(
            'm8000@test.gewis.nl',
            $mapped->emails[0]->value,
        );
        self::assertTrue($mapped->emails[0]->primary);
        self::assertSame(
            'work',
            $mapped->emails[0]->type,
        );
        self::assertSame(
            'jan.de.vries@example.org',
            $mapped->emails[1]->value,
        );
        self::assertFalse($mapped->emails[1]->primary);
        self::assertSame(
            'home',
            $mapped->emails[1]->type,
        );
    }

    public function testAMemberWithoutAnEmailCarriesOnlyTheAlias(): void
    {
        $mapped = $this->mapper()->map(new UserScimSource('8000', 'Jan', 'de Vries'));

        self::assertCount(
            1,
            $mapped->emails,
        );
        self::assertSame(
            'm8000@test.gewis.nl',
            $mapped->emails[0]->value,
        );
        self::assertTrue($mapped->emails[0]->primary);
    }

    public function testAnEmptyEmailIsTreatedAsMissing(): void
    {
        $mapped = $this->mapper()->map(new UserScimSource('8000', 'Jan', 'de Vries', ''));

        self::assertCount(
            1,
            $mapped->emails,
        );
        self::assertSame(
            'm8000@test.gewis.nl',
            $mapped->emails[0]->value,
        );
    }

    public function testItReadsTheLidnrFromASyncUserName(): void
    {
        self::assertSame(
            8000,
            UserScimMapper::lidnrForUserName('m8000'),
        );
        self::assertNull(UserScimMapper::lidnrForUserName('akadmin'));
        self::assertNull(UserScimMapper::lidnrForUserName('m'));
    }

    public function testAnInactiveMemberIsPushedInactive(): void
    {
        $mapped = $this->mapper()->map(new UserScimSource('8000', 'Jan', 'de Vries', active: false));

        self::assertFalse($mapped->active);
    }

    public function testUnicodeNamesAreKeptByteExact(): void
    {
        $mapped = $this->mapper()->map(new UserScimSource('90040', 'Zoë', 'Müller-Schäfer 田中太郎'));

        self::assertSame(
            'Zoë',
            $mapped->givenName,
        );
        self::assertSame(
            'Müller-Schäfer 田中太郎',
            $mapped->familyName,
        );
        self::assertSame(
            'Zoë Müller-Schäfer 田中太郎',
            $mapped->formattedName,
        );
    }

    public function testAnEmptyFirstNameLeavesAUsableFormattedName(): void
    {
        $mapped = $this->mapper()->map(new UserScimSource('8000', '', 'de Vries'));

        self::assertSame(
            'de Vries',
            $mapped->formattedName,
        );
    }

    private function mapper(): UserScimMapper
    {
        return new UserScimMapper(self::DOMAIN);
    }
}
