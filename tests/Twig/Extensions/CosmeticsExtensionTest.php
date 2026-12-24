<?php

declare(strict_types=1);

namespace App\Tests\Twig\Extensions;

use App\Entity\User\User;
use App\Twig\Extensions\CosmeticsExtension;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * The winter theme replacement and the snow script share the festive period. The festive effects setting still
 * controls the snow in the template, but the winter theme applies to everyone during the period. The extension is the
 * only place the period is written down.
 */
final class CosmeticsExtensionTest extends TestCase
{
    #[DataProvider('winterDates')]
    public function testTheWinterSeasonCoversTheFestivePeriod(
        string $date,
        bool $expected,
    ): void {
        self::assertSame(
            $expected,
            $this->extension(self::date($date))->winterSeason(),
        );
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function winterDates(): iterable
    {
        yield 'before the period' => [
            '2026-12-23 23:59:59',
            false,
        ];

        yield 'the start of the period' => [
            '2026-12-24 00:00:00',
            true,
        ];

        yield 'inside the period' => [
            '2026-12-28 12:00:00',
            true,
        ];

        yield 'the end of the period' => [
            '2026-12-31 23:59:59',
            true,
        ];

        yield 'after the period' => [
            '2027-01-01 00:00:00',
            false,
        ];
    }

    public function testWinterSeasonAppliesEvenWhenFestiveEffectsAreOff(): void
    {
        $user = self::createStub(User::class);
        $user->method('hasDisabledCosmetics')->willReturn(true);

        self::assertTrue($this->extension(self::date('2026-12-25 12:00:00'), $user)->winterSeason());
    }

    public function testTurningFestiveEffectsOffIsReadFromTheMember(): void
    {
        $user = self::createStub(User::class);
        $user->method('hasDisabledCosmetics')->willReturn(true);

        self::assertTrue($this->extension(self::date('2026-12-25 12:00:00'), $user)->cosmeticsDisabled());
        self::assertFalse($this->extension(self::date('2026-12-25 12:00:00'))->cosmeticsDisabled());
    }

    private function extension(
        DateTimeImmutable $now,
        ?UserInterface $user = null,
    ): CosmeticsExtension {
        $clock = self::createStub(ClockInterface::class);
        $clock->method('now')->willReturn($now);

        $tokenStorage = self::createStub(TokenStorageInterface::class);

        if (null !== $user) {
            $token = self::createStub(TokenInterface::class);
            $token->method('getUser')->willReturn($user);
            $tokenStorage->method('getToken')->willReturn($token);
        }

        return new CosmeticsExtension(
            $tokenStorage,
            $clock,
        );
    }

    private static function date(string $date): DateTimeImmutable
    {
        return new DateTimeImmutable($date);
    }
}
