<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service\Association;

use App\Entity\Association\Body as ProjectionBody;
use App\Entity\Association\BodyMember as ProjectionBodyMember;
use App\Entity\Association\Member as ProjectionMember;
use App\Entity\Association\SubDecision as ProjectionSubDecision;
use App\Entity\Association\SubDecision\Abrogation as ProjectionAbrogation;
use App\Entity\Association\SubDecision\Discharge as ProjectionDischarge;
use App\Entity\Association\SubDecision\Foundation as ProjectionFoundation;
use App\Entity\Association\SubDecision\Installation as ProjectionInstallation;
use App\Entity\Register\Enums\BodyTypes;
use App\Entity\Register\Enums\InstallationFunctions;
use App\Entity\Register\SubDecision as RegisterSubDecision;
use App\Service\Association\BodyService;
use App\Tests\Integration\DatabaseTestCase;
use App\Tests\Support\RegisterBuilder;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;

use function in_array;

/**
 * The body side of the projection: the bodies themselves, when they were founded and abolished, and who was in them.
 * A body is never written directly; it is derived from the decisions about it, which is what this service does.
 */
#[CoversClass(BodyService::class)]
final class BodyServiceTest extends DatabaseTestCase
{
    private EntityManagerInterface $projection;
    private RegisterBuilder $build;
    private BodyService $service;

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $register = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(
            EntityManagerInterface::class,
            $register,
        );

        $this->projection = $this->entityManager;
        $this->build = new RegisterBuilder($register);
        $this->service = self::getContainer()->get(BodyService::class);
    }

    public function testGenerateFoundationCreatesTheBody(): void
    {
        $meeting = $this->build->meeting(date: '2026-05-01');
        $foundation = $this->build->foundBody(
            $meeting,
            'ORG',
            'Organisatiecommissie',
            BodyTypes::Committee,
        );

        $projectedFoundation = $this->projected(
            $foundation,
            ProjectionFoundation::class,
        );
        self::assertInstanceOf(
            ProjectionFoundation::class,
            $projectedFoundation,
        );

        $body = $this->service->generateFoundation($projectedFoundation);
        $this->projection->flush();

        self::assertSame(
            'ORG',
            $body->abbr,
        );
        self::assertSame(
            'Organisatiecommissie',
            $body->name,
        );
        self::assertSame(
            BodyTypes::Committee,
            $body->type,
        );
        self::assertSame(
            '2026-05-01',
            $body->foundationDate->format('Y-m-d'),
        );
        self::assertSame(
            $projectedFoundation,
            $body->foundation,
        );
        self::assertTrue(
            in_array(
                $projectedFoundation,
                $body->getOrderedSubdecisions(),
                true,
            ),
        );
    }

    public function testGenerateFoundationUpdatesTheBodyRatherThanFoundingAnother(): void
    {
        $foundation = $this->build->foundBody(
            $this->build->meeting(),
            'ORT',
            'Oude naam',
        );
        $this->projection->clear();

        $projectedFoundation = $this->projected(
            $foundation,
            ProjectionFoundation::class,
        );
        $projectedFoundation->abbr = 'ORU';
        $projectedFoundation->name = 'Nieuwe naam';

        $this->service->generateFoundation($projectedFoundation);
        $this->projection->flush();
        $this->projection->clear();

        $body = $this->bodyOf('ORU');

        self::assertNotNull($body);
        self::assertSame(
            'Nieuwe naam',
            $body->name,
        );
        self::assertSame(
            1,
            $this->projection->getRepository(ProjectionBody::class)->count([
                'foundation' => $this->projected(
                    $foundation,
                    ProjectionFoundation::class,
                ),
            ]),
        );
    }

    /**
     * A body that is founded, abolished and founded again under the same abbreviation is two records, each with its
     * own dates, not one record that moves.
     */
    public function testAFoundationAfterAnAbrogationIsANewVersionOfTheBody(): void
    {
        $first = $this->build->foundBody(
            $this->build->meeting(date: '2026-01-01'),
            'VER',
            'Eerste versie',
        );
        $this->build->abrogate(
            $this->build->meeting(date: '2026-06-01'),
            $first,
        );
        $this->build->foundBody(
            $this->build->meeting(date: '2026-07-01'),
            'VER',
            'Tweede versie',
        );

        $bodies = $this->projection->getRepository(ProjectionBody::class)
            ->findBy(['abbr' => 'VER']);

        self::assertCount(
            2,
            $bodies,
        );

        $byName = [];
        foreach ($bodies as $body) {
            $byName[$body->name] = $body;
        }

        self::assertSame(
            '2026-06-01',
            $byName['Eerste versie']->abrogationDate?->format('Y-m-d'),
        );
        self::assertNull($byName['Tweede versie']->abrogationDate);
        self::assertSame(
            '2026-07-01',
            $byName['Tweede versie']->foundationDate->format('Y-m-d'),
        );
    }

    public function testGenerateAbrogationDatesTheBodyAndDischargesItsMembers(): void
    {
        $meeting = $this->build->meeting(date: '2026-02-01');
        $foundation = $this->build->foundBody(
            $meeting,
            'OAB',
            'Abrogatiecommissie',
        );
        $installation = $this->build->install(
            $meeting,
            $foundation,
            $this->build->member(),
            InstallationFunctions::Chair,
        );
        $abrogation = $this->build->abrogate(
            $this->build->meeting(date: '2026-06-15'),
            $foundation,
        );

        $projectedAbrogation = $this->projected(
            $abrogation,
            ProjectionAbrogation::class,
        );
        self::assertInstanceOf(
            ProjectionAbrogation::class,
            $projectedAbrogation,
        );

        $this->service->generateAbrogation($projectedAbrogation);
        $this->projection->flush();

        $body = $this->bodyOf('OAB');
        self::assertNotNull($body);
        self::assertSame(
            '2026-06-15',
            $body->abrogationDate?->format('Y-m-d'),
        );

        $bodyMember = $this->bodyMemberOf(
            $this->projected(
                $installation,
                ProjectionInstallation::class,
            ),
        );
        self::assertNotNull($bodyMember);
        self::assertSame(
            '2026-06-15',
            $bodyMember->dischargeDate?->format('Y-m-d'),
        );
    }

    /**
     * Someone who was already discharged when their body was abolished stays discharged on the day they left.
     */
    public function testGenerateAbrogationLeavesAnAlreadyDischargedMemberAlone(): void
    {
        $meeting = $this->build->meeting(date: '2026-02-01');
        $foundation = $this->build->foundBody(
            $meeting,
            'OAD',
            'Ontslagcommissie',
        );
        $installation = $this->build->install(
            $meeting,
            $foundation,
            $this->build->member(),
            InstallationFunctions::Member,
        );
        $this->build->discharge(
            $this->build->meeting(date: '2026-03-01'),
            $installation,
        );
        $abrogation = $this->build->abrogate(
            $this->build->meeting(date: '2026-06-15'),
            $foundation,
        );

        $this->service->generateAbrogation($this->projected($abrogation, ProjectionAbrogation::class));
        $this->projection->flush();

        $bodyMember = $this->bodyMemberOf(
            $this->projected(
                $installation,
                ProjectionInstallation::class,
            ),
        );
        self::assertNotNull($bodyMember);
        self::assertSame(
            '2026-03-01',
            $bodyMember->dischargeDate?->format('Y-m-d'),
        );

        // Abolishing it again cannot move an existing discharge.
        $this->service->generateAbrogation($this->projected($abrogation, ProjectionAbrogation::class));
        $this->projection->flush();

        self::assertSame(
            '2026-03-01',
            $bodyMember->dischargeDate->format('Y-m-d'),
        );
    }

    public function testGenerateAbrogationThrowsWhenTheBodyIsGone(): void
    {
        $foundation = $this->build->foundBody(
            $this->build->meeting(),
            'OAM',
            'Verdwenencommissie',
        );
        $abrogation = $this->build->abrogate(
            $this->build->meeting(date: '2026-06-15'),
            $foundation,
        );

        $body = $this->bodyOf('OAM');
        self::assertNotNull($body);
        $this->projection->remove($body);
        $this->projection->flush();
        $this->projection->clear();

        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIsOrContains('Abrogation without Body');

        $this->service->generateAbrogation($this->projected($abrogation, ProjectionAbrogation::class));
    }

    public function testGenerateInstallationAddsEveryFunctionOfTheDecision(): void
    {
        $meeting = $this->build->meeting(date: '2026-02-01');
        $foundation = $this->build->foundBody(
            $meeting,
            'OIN',
            'Installatiecommissie',
        );
        $member = $this->build->member();
        $chair = $this->build->install(
            $meeting,
            $foundation,
            $member,
            InstallationFunctions::Chair,
            InstallationFunctions::Secretary,
        );

        $bodyMembers = $this->projection->getRepository(ProjectionBodyMember::class)
            ->findBy(['body' => $this->bodyOf('OIN')]);

        self::assertCount(
            2,
            $bodyMembers,
        );

        $functions = [];
        foreach ($bodyMembers as $bodyMember) {
            $functions[] = $bodyMember->function;
            self::assertSame(
                $member->lidnr,
                $bodyMember->member->lidnr,
            );
            self::assertSame(
                '2026-02-01',
                $bodyMember->installDate->format('Y-m-d'),
            );
            self::assertNull($bodyMember->dischargeDate);
        }

        self::assertEqualsCanonicalizing(
            [
                InstallationFunctions::Chair,
                InstallationFunctions::Secretary,
            ],
            $functions,
        );

        // Calling it again finds the memberships instead of adding a second pair.
        foreach ($chair->decision->getSubdecisions() as $subDecision) {
            $this->service->generateInstallation($this->projected($subDecision, ProjectionInstallation::class));
        }

        $this->projection->flush();

        self::assertCount(
            2,
            $this->projection->getRepository(ProjectionBodyMember::class)
                ->findBy(['body' => $this->bodyOf('OIN')]),
        );
    }

    public function testGenerateInstallationThrowsWhenTheBodyIsGone(): void
    {
        $meeting = $this->build->meeting();
        $foundation = $this->build->foundBody(
            $meeting,
            'OIE',
            'Foutcommissie',
        );
        $installation = $this->build->install(
            $meeting,
            $foundation,
            $this->build->member(),
            InstallationFunctions::Member,
        );

        $body = $this->bodyOf('OIE');
        self::assertNotNull($body);
        $this->projection->remove($body);
        $this->projection->flush();
        $this->projection->clear();

        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIsOrContains('Installation without Body');

        $projected = $this->projected(
            $installation,
            ProjectionInstallation::class,
        );
        self::assertInstanceOf(
            ProjectionInstallation::class,
            $projected,
        );

        $this->service->generateInstallation($projected);
    }

    public function testGenerateDischargeOnlyEndsTheInstallationItNames(): void
    {
        $meeting = $this->build->meeting(date: '2026-02-01');
        $foundation = $this->build->foundBody(
            $meeting,
            'ODIS',
            'Ontslagcommissie',
        );
        $first = $this->build->install(
            $meeting,
            $foundation,
            $this->build->member(),
            InstallationFunctions::Chair,
        );
        $second = $this->build->install(
            $meeting,
            $foundation,
            $this->build->member(),
            InstallationFunctions::Secretary,
        );

        $discharge = $this->build->discharge(
            $this->build->meeting(date: '2026-05-01'),
            $first,
        );

        $this->service->generateDischarge($this->projected($discharge, ProjectionDischarge::class));
        $this->projection->flush();

        $firstMember = $this->bodyMemberOf(
            $this->projected($first),
        );
        $secondMember = $this->bodyMemberOf(
            $this->projected($second),
        );

        self::assertNotNull($firstMember);
        self::assertNotNull($secondMember);
        self::assertSame(
            '2026-05-01',
            $firstMember->dischargeDate?->format('Y-m-d'),
        );
        self::assertNull($secondMember->dischargeDate);
        self::assertCount(
            2,
            $this->bodyOf('ODIS')?->getMembers() ?? [],
        );
    }

    /**
     * An installation that was annulled before the discharge was decided never put anyone in the body, so there is
     * nobody to discharge.
     */
    public function testGenerateDischargeWithoutAnBodyMemberDoesNothing(): void
    {
        $meeting = $this->build->meeting(date: '2026-02-01');
        $foundation = $this->build->foundBody(
            $meeting,
            'ODN',
            'Nooitgeweestcommissie',
        );
        $installation = $this->build->install(
            $meeting,
            $foundation,
            $this->build->member(),
            InstallationFunctions::Member,
        );
        $this->build->annul(
            $this->build->meeting(date: '2026-03-01'),
            $installation->decision,
        );
        $discharge = $this->build->discharge(
            $this->build->meeting(date: '2026-04-01'),
            $installation,
        );

        self::assertNull(
            $this->bodyMemberOf(
                $this->projected(
                    $installation,
                    ProjectionInstallation::class,
                ),
            ),
        );

        $this->projection->clear();

        // A second pass over the discharge finds the same nothing, and raises no error.
        $this->service->generateDischarge($this->projected($discharge, ProjectionDischarge::class));
        $this->projection->flush();

        self::assertNull(
            $this->bodyMemberOf(
                $this->projected(
                    $installation,
                    ProjectionInstallation::class,
                ),
            ),
        );
    }

    /**
     * The register refuses to remove a member a decision names; the projection refuses it through the same constraint.
     */
    public function testAnInstalledMemberCannotBeRemovedFromTheProjection(): void
    {
        $meeting = $this->build->meeting(date: '2026-02-01');
        $foundation = $this->build->foundBody(
            $meeting,
            'ODR',
            'Onverwijderbarecommissie',
        );
        $member = $this->build->member();
        $this->build->install(
            $meeting,
            $foundation,
            $member,
            InstallationFunctions::Member,
        );

        $projectedMember = $this->projection->getRepository(ProjectionMember::class)
            ->find($member->lidnr);
        self::assertNotNull($projectedMember);

        $this->projection->remove($projectedMember);

        $this->expectException(ForeignKeyConstraintViolationException::class);

        $this->projection->flush();
    }

    /**
     * @template T of ProjectionSubDecision
     *
     * @param class-string<T>|null $type
     *
     * @return ($type is class-string<T> ? T : ProjectionSubDecision)
     */
    private function projected(
        RegisterSubDecision $subDecision,
        ?string $type = null,
    ): ProjectionSubDecision {
        $projected = $this->projection->getRepository(ProjectionSubDecision::class)->find([
            'meeting_type' => $subDecision->getMeetingType(),
            'meeting_number' => $subDecision->getMeetingNumber(),
            'decision_point' => $subDecision->getDecisionPoint(),
            'decision_number' => $subDecision->getDecisionNumber(),
            'sequence' => $subDecision->sequence,
        ]);

        self::assertNotNull($projected);

        if (null !== $type) {
            self::assertInstanceOf(
                $type,
                $projected,
            );
        }

        return $projected;
    }

    private function bodyOf(string $abbreviation): ?ProjectionBody
    {
        return $this->projection->getRepository(ProjectionBody::class)
            ->findOneBy(['abbr' => $abbreviation]);
    }

    private function bodyMemberOf(ProjectionSubDecision $installation): ?ProjectionBodyMember
    {
        return $this->projection->getRepository(ProjectionBodyMember::class)
            ->findOneBy(['installation' => $installation]);
    }
}
