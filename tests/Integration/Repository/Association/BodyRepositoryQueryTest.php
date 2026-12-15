<?php

declare(strict_types=1);

namespace App\Tests\Integration\Repository\Association;

use App\Entity\Association\Body;
use App\Entity\Association\BodyLabel;
use App\Entity\Register\Enums\BodyTypes;
use App\Repository\Association\BodyRepository;
use App\Tests\Integration\DatabaseTestCase;
use DateTimeImmutable;
use Override;

use function array_map;
use function count;
use function iterator_to_array;

final class BodyRepositoryQueryTest extends DatabaseTestCase
{
    private BodyRepository $repository;

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->repository = self::getContainer()->get(BodyRepository::class);
    }

    public function testPaginateBodiesFiltersTypeAndAbrogation(): void
    {
        $page = iterator_to_array(
            $this->repository->paginateBodies(
                BodyTypes::Committee,
                false,
                1,
                2,
            ),
            false,
        );

        self::assertCount(
            2,
            $page,
        );

        $previous = '';
        foreach ($page as $body) {
            self::assertSame(
                BodyTypes::Committee,
                $body->type,
            );
            self::assertTrue(
                null === $body->abrogationDate || $body->abrogationDate > new DateTimeImmutable(),
            );
            self::assertGreaterThanOrEqual(
                $previous,
                $body->abbr,
            );
            $previous = $body->abbr;
        }

        $includingAbrogated = iterator_to_array(
            $this->repository->paginateBodies(
                BodyTypes::Committee,
                true,
                1,
                5000,
            ),
            false,
        );

        $abrogated = 0;
        foreach ($includingAbrogated as $body) {
            if (null === $body->abrogationDate) {
                continue;
            }

            $abrogated++;
        }

        self::assertGreaterThan(
            0,
            $abrogated,
        );
    }

    public function testFindOverviewIdsSplitsAbrogatedFromStandingBodies(): void
    {
        $standing = $this->repository->findOverviewIds(
            BodyTypes::Committee,
            false,
        );
        $abrogated = $this->repository->findOverviewIds(
            BodyTypes::Committee,
            true,
        );

        self::assertNotEmpty($standing);
        self::assertNotEmpty($abrogated);

        foreach ($this->repository->findOverviewByIds($standing) as $body) {
            self::assertSame(
                BodyTypes::Committee,
                $body->type,
            );
            self::assertTrue(
                null === $body->abrogationDate || $body->abrogationDate > new DateTimeImmutable(),
            );
        }

        foreach ($this->repository->findOverviewByIds($abrogated) as $body) {
            self::assertLessThanOrEqual(
                new DateTimeImmutable(),
                $body->abrogationDate,
            );
        }
    }

    public function testFindOverviewIdsSearchesNamesAndAbbreviations(): void
    {
        $ids = $this->repository->findOverviewIds(
            BodyTypes::Committee,
            false,
            'bac',
        );

        self::assertNotEmpty($ids);
        $bodies = $this->repository->findOverviewByIds($ids);
        self::assertSame(
            'BAC',
            $bodies[0]->abbr,
        );

        self::assertSame(
            [],
            $this->repository->findOverviewIds(
                BodyTypes::Committee,
                false,
                'zzzznotfound',
            ),
        );
    }

    public function testFindOverviewIdsFiltersOnTheLiveRevisionsLabels(): void
    {
        $bac = $this->body('BAC');
        $labels = $bac->bodyInformation?->getLiveRevision()?->getLabels();
        self::assertNotNull($labels);
        self::assertNotEmpty($labels);

        $label = $labels->first();
        self::assertInstanceOf(
            BodyLabel::class,
            $label,
        );

        $ids = $this->repository->findOverviewIds(
            BodyTypes::Committee,
            false,
            '',
            [(int) $label->id],
        );

        self::assertContains(
            (int) $bac->id,
            $ids,
        );
        foreach ($this->repository->findOverviewByIds($ids) as $body) {
            $bodyLabels = $body->bodyInformation?->getLiveRevision()?->getLabels();
            self::assertNotNull($bodyLabels);
            $assigned = array_map(
                static fn (BodyLabel $assignedLabel): int => (int) $assignedLabel->id,
                $bodyLabels->toArray(),
            );
            self::assertContains(
                (int) $label->id,
                $assigned,
            );
        }
    }

    public function testFindOverviewByIdsKeepsTheRequestedOrderAndSkipsUnknownIds(): void
    {
        $ids = $this->repository->findOverviewIds(
            BodyTypes::Committee,
            false,
        );
        self::assertGreaterThanOrEqual(
            2,
            count($ids),
        );

        $requested = [
            $ids[1],
            $ids[0],
            999999,
        ];
        $bodies = $this->repository->findOverviewByIds($requested);

        self::assertCount(
            2,
            $bodies,
        );
        self::assertSame(
            (int) $ids[1],
            (int) $bodies[0]->id,
        );
        self::assertSame(
            (int) $ids[0],
            (int) $bodies[1]->id,
        );
        self::assertSame(
            [],
            $this->repository->findOverviewByIds([]),
        );
    }

    public function testFindActiveByIdLeavesOutAbrogatedBodies(): void
    {
        $bac = $this->body('BAC');
        self::assertSame(
            $bac->id,
            $this->repository->findActiveById((int) $bac->id)?->id,
        );

        $abrogated = $this->body('SUD');
        self::assertNull($this->repository->findActiveById((int) $abrogated->id));
    }

    public function testFindBodyLoadsTheBodysMembers(): void
    {
        $bac = $this->body('BAC');

        $body = $this->repository->findBody((int) $bac->id);

        self::assertNotNull($body);
        self::assertNotEmpty(iterator_to_array($body->getMembers()));
        self::assertNull($this->repository->findBody(999999));
    }

    public function testWarmPageAssociationsLoadsTheBodysPage(): void
    {
        $bac = $this->body('BAC');

        $this->repository->warmPageAssociations([]);
        $this->repository->warmPageAssociations([$bac]);

        self::assertNotNull($bac->bodyInformation);
        self::assertNotNull($bac->bodyInformation->getLiveRevision());
        self::assertSame(
            'BAC',
            $bac->bodyInformation
                ->getLiveRevision()
                ->getBody()
                ->abbr,
        );
    }

    private function body(string $abbr): Body
    {
        $bodies = $this->entityManager->getRepository(Body::class)->findBy(['abbr' => $abbr]);
        self::assertNotEmpty($bodies);

        return $bodies[0];
    }
}
