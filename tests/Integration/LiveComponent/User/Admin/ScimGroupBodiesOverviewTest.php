<?php

declare(strict_types=1);

namespace App\Tests\Integration\LiveComponent\User\Admin;

use App\Entity\Association\BoardMember;
use App\Entity\Association\Body;
use App\Entity\User\Group;
use App\Repository\Association\BoardMemberRepository;
use App\Repository\Association\BodyRepository;
use App\Tests\Integration\DatabaseTestCase;
use App\Tests\Support\BuildsScimAdministration;
use App\Twig\Components\User\Admin\ScimGroupBodiesOverview;
use DateTimeImmutable;

use function array_map;
use function count;
use function mb_strtolower;

final class ScimGroupBodiesOverviewTest extends DatabaseTestCase
{
    use BuildsScimAdministration;

    public function testTheAdminListContainsOnlyActiveBodiesAndCountsCustomGroups(): void
    {
        $this->authenticate(8000);

        $body = $this->anActiveBody();
        $this->aCustomGroup(
            $body,
            'BODY_' . $body->abbr . '_FIRST',
        );
        $this->aCustomGroup(
            $body,
            'BODY_' . $body->abbr . '_SECOND',
        );
        $derived = new Group(
            displayName: 'BODY_' . $body->abbr,
        );
        $derived->sourceKey = $body->foundation->getHash();
        $this->entityManager->persist($derived);
        $this->entityManager->flush();

        $overview = $this->overview();
        $rows = $overview->getBodies();

        self::assertSame(
            count(
                self::getContainer()->get(BodyRepository::class)->findAllForSyncSelect(),
            ),
            $overview->getTotalCount(),
        );

        $found = null;
        foreach ($rows as $row) {
            self::assertFalse($row->body->isAbrogated());
            if ($row->body->id !== $body->id) {
                continue;
            }

            $found = $row;
        }

        self::assertNotNull($found);
        self::assertSame(
            2,
            $found->customGroupCount,
        );
    }

    public function testSearchFiltersBodiesByName(): void
    {
        $this->authenticate(8000);
        $body = $this->anActiveBody();

        $overview = $this->overview();
        $overview->search = $body->name;

        $rows = $overview->getBodies();
        self::assertNotEmpty($rows);
        foreach ($rows as $row) {
            self::assertStringContainsString(
                mb_strtolower($body->name),
                mb_strtolower($row->body->name),
            );
        }
    }

    public function testAnInstalledMemberOnlySeesInstalledBodies(): void
    {
        $chair = $this->aBodyChair();
        $this->authenticate($chair->member->lidnr);

        $installed = [];
        foreach ($chair->member->getCurrentBodyInstallations() as $installation) {
            $installed[] = (int) $installation->body->id;
        }

        $overview = $this->overview();
        $rows = $overview->getBodies();

        self::assertNotEmpty($rows);
        foreach ($rows as $row) {
            self::assertContains(
                (int) $row->body->id,
                $installed,
            );
        }

        self::assertContains(
            (int) $chair->body->id,
            array_map(
                static fn ($row): int => (int) $row->body->id,
                $rows,
            ),
        );
    }

    public function testTheBoardSeesEveryActiveBody(): void
    {
        $now = new DateTimeImmutable();
        $boardMember = null;
        foreach (self::getContainer()->get(BoardMemberRepository::class)->findAll() as $candidate) {
            if (
                $candidate->installDate <= $now
                && (
                    null === $candidate->releaseDate
                    || $candidate->releaseDate > $now
                )
                && (
                    null === $candidate->dischargeDate
                    || $candidate->dischargeDate > $now
                )
            ) {
                $boardMember = $candidate;

                break;
            }
        }

        self::assertInstanceOf(
            BoardMember::class,
            $boardMember,
        );
        $this->authenticate($boardMember->member->lidnr);

        $overview = $this->overview();
        self::assertSame(
            count(
                self::getContainer()->get(BodyRepository::class)->findAllForSyncSelect(),
            ),
            $overview->getTotalCount(),
        );
    }

    private function overview(): ScimGroupBodiesOverview
    {
        $overview = self::getContainer()->get(ScimGroupBodiesOverview::class);
        self::assertInstanceOf(
            ScimGroupBodiesOverview::class,
            $overview,
        );

        return $overview;
    }

    private function anActiveBody(): Body
    {
        $body = self::getContainer()->get(BodyRepository::class)->findAllForSyncSelect()[0];
        self::assertInstanceOf(
            Body::class,
            $body,
        );

        return $body;
    }
}
