<?php

declare(strict_types=1);

namespace App\ViewModel\Activity;

use App\Entity\Association\Body;

use function sprintf;

/**
 * One entry of the organising-party filter on the activity overview. An abbreviation is reused: a committee is
 * abrogated and years later another is founded under the same letters, and both may have organised activities. The
 * abrogated one is then labelled with the years it existed, so the two entries can be told apart.
 */
final readonly class BodyOption
{
    public function __construct(
        public int $id,
        public string $label,
        public bool $abrogated,
    ) {
    }

    /**
     * @param Body[] $bodies
     *
     * @return list<self>
     */
    public static function fromBodies(array $bodies): array
    {
        $perAbbreviation = [];
        foreach ($bodies as $body) {
            $perAbbreviation[$body->abbr] = ($perAbbreviation[$body->abbr] ?? 0) + 1;
        }

        $options = [];
        foreach ($bodies as $body) {
            $abrogated = $body->isAbrogated();
            $label = $body->abbr;

            if (
                $abrogated
                && $perAbbreviation[$body->abbr] > 1
            ) {
                $label .= sprintf(
                    ' (%s - %s)',
                    $body->foundationDate->format('Y'),
                    $body->abrogationDate?->format('Y'),
                );
            }

            $options[] = new self(
                (int) $body->id,
                $label,
                $abrogated,
            );
        }

        return $options;
    }
}
