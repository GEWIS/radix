<?php

declare(strict_types=1);

namespace App\Twig\Components\Application;

use Random\Engine\Mt19937;
use Random\Randomizer;
use Symfony\UX\LiveComponent\Attribute\LiveProp;

use function mt_getrandmax;
use function random_int;

/**
 * The display order of an overview: drawn once per visitor at mount, kept as a seed for as long as the visitor stays
 * on the page, so typing in the search does not reshuffle the list underneath. Neither the seed nor the drawn order is
 * client-writable: the seed is part of the signed props, so a crafted request can neither reshuffle the list
 * mid-page nor request an arbitrarily large page. The seed's ceiling is inside the range JavaScript represents
 * exactly, since the props go through JSON.parse in the browser and a rounded seed fails the checksum.
 */
trait SeededShuffleTrait
{
    #[LiveProp]
    public int $seed = 0;

    protected function drawSeed(): void
    {
        $this->seed = random_int(
            0,
            mt_getrandmax(),
        );
    }

    /**
     * The ids in this visitor's order. A seeded Mt19937 rather than the global generator, so drawing this order
     * does not affect the rest of the request's randomness.
     *
     * @param int[] $ids
     *
     * @return int[]
     */
    protected function shuffleIds(array $ids): array
    {
        return new Randomizer(
            new Mt19937($this->seed),
        )->shuffleArray($ids);
    }
}
