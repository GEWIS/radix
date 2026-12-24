<?php

declare(strict_types=1);

namespace App\Twig\Extensions;

use App\Entity\User\User;
use DateTimeInterface;
use Override;
use Psr\Clock\ClockInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Exposes `cosmetics_disabled()` and `winter_season()` to templates.
 *
 * `cosmetics_disabled()` is true only when the current user is a member who has turned the festive cosmetics off.
 * Anonymous visitors have no such setting, so they always keep cosmetics on. `winter_season()` is true during the
 * period that drives the snow script and the seasonal theme replacement; it does not depend on the member's cosmetics
 * setting, because the winter theme replaces the normal themes for everyone during that period.
 */
class CosmeticsExtension extends AbstractExtension
{
    private const string WINTER_START = '12-24';
    private const string WINTER_END = '12-31';

    public function __construct(
        private readonly TokenStorageInterface $tokenStorage,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * @return TwigFunction[]
     */
    #[Override]
    public function getFunctions(): array
    {
        return [
            new TwigFunction(
                'cosmetics_disabled',
                $this->cosmeticsDisabled(...),
            ),
            new TwigFunction(
                'winter_season',
                $this->winterSeason(...),
            ),
        ];
    }

    public function cosmeticsDisabled(): bool
    {
        $user = $this->tokenStorage->getToken()?->getUser();

        return $user instanceof User
            && $user->hasDisabledCosmetics();
    }

    public function winterSeason(): bool
    {
        return $this->isWinterDate($this->clock->now());
    }

    private function isWinterDate(DateTimeInterface $now): bool
    {
        $monthDay = $now->format('m-d');

        return $monthDay >= self::WINTER_START && $monthDay <= self::WINTER_END;
    }
}
