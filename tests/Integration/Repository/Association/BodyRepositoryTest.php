<?php

declare(strict_types=1);

namespace App\Tests\Integration\Repository\Association;

use App\Entity\Association\Body;
use App\Entity\Register\Enums\BodyTypes;
use App\Repository\Association\BodyRepository;
use App\Tests\Integration\DatabaseTestCase;

use function array_map;
use function count;
use function rsort;

/**
 * An abbreviation belongs to whichever body currently has it, and to every body that had it before. Reading only
 * the newest one is what made the older ones unreachable, so this pins that all of them come back and in which order.
 */
final class BodyRepositoryTest extends DatabaseTestCase
{
    public function testEveryBodyThatHadAnAbbreviationComesBackNewestFirst(): void
    {
        $iterations = $this->repository()->findAllByAbbr(
            'GETÉST',
            BodyTypes::Committee,
        );

        self::assertGreaterThan(
            1,
            count($iterations),
            'The seed is expected to contain a reused abbreviation.',
        );

        $years = array_map(
            static fn (Body $body): int => (int) $body->foundationDate->format('Y'),
            $iterations,
        );

        $sorted = $years;
        rsort($sorted);

        self::assertSame(
            $sorted,
            $years,
        );
    }

    /**
     * The type is part of what an abbreviation means, so asking for the wrong one finds nothing rather than the body
     * of another kind that happens to share the letters.
     */
    public function testABodyOfAnotherKindIsNotReturned(): void
    {
        self::assertSame(
            [],
            $this->repository()->findAllByAbbr(
                'GETÉST',
                BodyTypes::Fraternity,
            ),
        );
    }

    /**
     * The overviews narrow by type: the enum is bound as a value, and naming it as the parameter's column type fails
     * the query.
     */
    public function testTheOverviewsCanNarrowByType(): void
    {
        self::assertNotEmpty($this->repository()->findActive(BodyTypes::Committee));
        self::assertNotEmpty($this->repository()->findAbrogated(BodyTypes::Committee));
    }

    private function repository(): BodyRepository
    {
        return self::getContainer()->get(BodyRepository::class);
    }
}
