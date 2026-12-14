<?php

declare(strict_types=1);

namespace App\Tests\Integration\Repository\Association;

use App\Entity\Association\Body;
use App\Entity\Association\BodyMember;
use App\Entity\Register\Enums\InstallationFunctions;
use App\Entity\Register\Enums\MeetingTypes;
use App\Repository\Association\BodyMemberRepository;
use App\Tests\Integration\DatabaseTestCase;
use App\Tests\Support\RegisterBuilder;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Override;

use function count;
use function iterator_to_array;

final class BodyMemberRepositoryTest extends DatabaseTestCase
{
    private BodyMemberRepository $repository;

    private EntityManagerInterface $register;

    private RegisterBuilder $build;

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $register = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(
            EntityManagerInterface::class,
            $register,
        );

        $this->register = $register;
        $this->repository = self::getContainer()->get(BodyMemberRepository::class);
        $this->build = new RegisterBuilder($register);
    }

    public function testPaginateByBodyLeavesOutDischargedMembersUnlessAsked(): void
    {
        $meeting = $this->build->meeting();
        $body = $this->build->foundBody(
            $meeting,
            'OMB',
            'Orgaanleden testcommissie',
        );
        $current = $this->build->member();
        $this->build->install(
            $meeting,
            $body,
            $current,
            InstallationFunctions::Member,
        );
        $former = $this->build->member();
        $formerInstallation = $this->build->install(
            $meeting,
            $body,
            $former,
            InstallationFunctions::Member,
        );
        $this->build->discharge(
            $this->build->meeting(
                MeetingTypes::ALV,
                '2026-09-01',
            ),
            $formerInstallation,
        );

        $bodyId = $this->bodyId('OMB');

        $currentLidnrs = $this->memberNumbers($this->repository->paginateByBody(
            $bodyId,
            false,
            false,
            1,
            100,
        ));
        $allLidnrs = $this->memberNumbers($this->repository->paginateByBody(
            $bodyId,
            true,
            false,
            1,
            100,
        ));

        self::assertContains(
            $current->lidnr,
            $currentLidnrs,
        );
        self::assertNotContains(
            $former->lidnr,
            $currentLidnrs,
        );
        self::assertContains(
            $former->lidnr,
            $allLidnrs,
        );
    }

    public function testPaginateByBodyLeavesOutDeletedMembersUnlessAsked(): void
    {
        $meeting = $this->build->meeting();
        $body = $this->build->foundBody(
            $meeting,
            'OMD',
            'Verwijderde leden testcommissie',
        );
        $member = $this->build->member();
        $this->build->install(
            $meeting,
            $body,
            $member,
            InstallationFunctions::Member,
        );
        $member->deleted = true;
        $this->register->flush();

        $bodyId = $this->bodyId('OMD');

        self::assertNotContains(
            $member->lidnr,
            $this->memberNumbers($this->repository->paginateByBody(
                $bodyId,
                true,
                false,
                1,
                100,
            )),
        );
        self::assertContains(
            $member->lidnr,
            $this->memberNumbers($this->repository->paginateByBody(
                $bodyId,
                true,
                true,
                1,
                100,
            )),
        );
    }

    public function testPaginateByBodyOrdersByMemberNumberAndClampsThePage(): void
    {
        $body = $this->entityManager->getRepository(Body::class)->findOneBy(['abbr' => 'BAC']);
        self::assertInstanceOf(
            Body::class,
            $body,
        );

        $page = iterator_to_array(
            $this->repository->paginateByBody(
                (int) $body->id,
                true,
                true,
                1,
                2,
            ),
            false,
        );

        self::assertLessThanOrEqual(
            2,
            count($page),
        );

        $previous = 0;
        foreach ($page as $bodyMember) {
            self::assertLessThanOrEqual(
                $bodyMember->member->lidnr,
                $previous,
            );
            $previous = $bodyMember->member->lidnr;
        }
    }

    public function testPaginateByMemberIncludesHistoricalInstallationsOnlyWhenAsked(): void
    {
        $meeting = $this->build->meeting();
        $body = $this->build->foundBody(
            $meeting,
            'OMM',
            'Ledenhistorie testcommissie',
        );
        $member = $this->build->member();
        $installation = $this->build->install(
            $meeting,
            $body,
            $member,
            InstallationFunctions::Member,
        );
        $this->build->discharge(
            $this->build->meeting(
                MeetingTypes::ALV,
                '2026-09-01',
            ),
            $installation,
        );

        $current = iterator_to_array($this->repository->paginateByMember(
            $member->lidnr,
            false,
            1,
            100,
        ));
        $all = iterator_to_array($this->repository->paginateByMember(
            $member->lidnr,
            true,
            1,
            100,
        ));

        self::assertCount(
            0,
            $current,
        );
        self::assertCount(
            1,
            $all,
        );
        self::assertSame(
            'OMM',
            $all[0]->body->abbr,
        );
        self::assertNotNull($all[0]->dischargeDate);
        self::assertLessThanOrEqual(
            new DateTimeImmutable(),
            $all[0]->dischargeDate,
        );
        self::assertInstanceOf(
            BodyMember::class,
            $all[0],
        );
    }

    public function testPaginateByMemberOrdersByBodyAbbreviation(): void
    {
        $meeting = $this->build->meeting();
        $first = $this->build->foundBody(
            $meeting,
            'AAA',
            'Eerste testcommissie',
        );
        $second = $this->build->foundBody(
            $meeting,
            'ZZZ',
            'Tweede testcommissie',
        );
        $member = $this->build->member();
        $this->build->install(
            $meeting,
            $second,
            $member,
            InstallationFunctions::Member,
        );
        $this->build->install(
            $meeting,
            $first,
            $member,
            InstallationFunctions::Member,
        );

        $page = iterator_to_array(
            $this->repository->paginateByMember(
                $member->lidnr,
                false,
                1,
                100,
            ),
            false,
        );

        self::assertCount(
            2,
            $page,
        );
        self::assertSame(
            'AAA',
            $page[0]->body->abbr,
        );
        self::assertSame(
            'ZZZ',
            $page[1]->body->abbr,
        );
    }

    private function bodyId(string $abbr): int
    {
        $body = $this->entityManager->getRepository(Body::class)->findOneBy(['abbr' => $abbr]);
        self::assertInstanceOf(
            Body::class,
            $body,
        );

        return (int) $body->id;
    }

    /**
     * @param iterable<BodyMember> $page
     *
     * @return list<int>
     */
    private function memberNumbers(iterable $page): array
    {
        $numbers = [];
        foreach ($page as $bodyMember) {
            $numbers[] = $bodyMember->member->lidnr;
        }

        return $numbers;
    }
}
