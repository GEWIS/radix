<?php

declare(strict_types=1);

namespace App\Tests\Integration\Repository\Association\SubDecision;

use App\Entity\Association\SubDecision as Projection;
use App\Entity\Register\Enums\InstallationFunctions;
use App\Entity\Register\Enums\MeetingTypes;
use App\Entity\Register\Meeting;
use App\Entity\Register\SubDecision as Register;
use App\Repository\Association\SubDecision as ProjectionRepository;
use App\Repository\Register\SubDecision as RegisterRepository;
use App\Tests\Integration\DatabaseTestCase;
use App\Tests\Support\RegisterBuilder;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ObjectRepository;
use Override;

use function assert;

final class SubDecisionRepositoriesTest extends DatabaseTestCase
{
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
        $this->build = new RegisterBuilder($register);
    }

    public function testFoundationRepository(): void
    {
        $meeting = $this->build->meeting();
        $foundation = $this->build->foundOrgan(
            $meeting,
            'SF1',
            'Subdecision foundation',
        );

        $registerRow = $this->findOne(
            RegisterRepository\FoundationRepository::class,
            Register\Foundation::class,
            $this->address($foundation),
        );
        $projectionRow = $this->findOne(
            ProjectionRepository\FoundationRepository::class,
            Projection\Foundation::class,
            $this->address($foundation),
        );

        self::assertNotNull($registerRow);
        self::assertNotNull($projectionRow);
        self::assertSame(
            'SF1',
            $registerRow->abbr,
        );
        self::assertSame(
            'SF1',
            $projectionRow->abbr,
        );
        self::assertSame(
            'committee',
            $projectionRow->organType->value,
        );
    }

    public function testInstallationRepository(): void
    {
        $meeting = $this->build->meeting();
        $organ = $this->build->foundOrgan($meeting);
        $member = $this->build->member();
        $installation = $this->build->install(
            $meeting,
            $organ,
            $member,
            InstallationFunctions::Member,
        );

        $registerRow = $this->findOne(
            RegisterRepository\InstallationRepository::class,
            Register\Installation::class,
            $this->address($installation),
        );
        $projectionRow = $this->findOne(
            ProjectionRepository\InstallationRepository::class,
            Projection\Installation::class,
            $this->address($installation),
        );

        self::assertNotNull($registerRow);
        self::assertNotNull($projectionRow);
        self::assertSame(
            InstallationFunctions::Member,
            $registerRow->function,
        );
        self::assertSame(
            InstallationFunctions::Member,
            $projectionRow->function,
        );
    }

    public function testDischargeRepository(): void
    {
        $meeting = $this->build->meeting();
        $organ = $this->build->foundOrgan($meeting);
        $member = $this->build->member();
        $installation = $this->build->install(
            $meeting,
            $organ,
            $member,
            InstallationFunctions::Member,
        );
        $discharge = $this->build->discharge(
            $meeting,
            $installation,
        );

        $registerRow = $this->findOne(
            RegisterRepository\DischargeRepository::class,
            Register\Discharge::class,
            $this->address($discharge),
        );
        $projectionRow = $this->findOne(
            ProjectionRepository\DischargeRepository::class,
            Projection\Discharge::class,
            $this->address($discharge),
        );

        self::assertNotNull($registerRow);
        self::assertNotNull($projectionRow);
        self::assertSame(
            1,
            $registerRow->installation->sequence,
        );
        self::assertSame(
            1,
            $projectionRow->installation->sequence,
        );
    }

    public function testReappointmentRepository(): void
    {
        $meeting = $this->build->meeting();
        $organ = $this->build->foundOrgan($meeting);
        $member = $this->build->member();
        $installation = $this->build->install(
            $meeting,
            $organ,
            $member,
            InstallationFunctions::Member,
        );
        $reappointment = $this->build->reappoint(
            $meeting,
            $installation,
        );

        $registerRow = $this->findOne(
            RegisterRepository\ReappointmentRepository::class,
            Register\Reappointment::class,
            $this->address($reappointment),
        );
        $projectionRow = $this->findOne(
            ProjectionRepository\ReappointmentRepository::class,
            Projection\Reappointment::class,
            $this->address($reappointment),
        );

        self::assertNotNull($registerRow);
        self::assertNotNull($projectionRow);
        self::assertSame(
            1,
            $registerRow->installation->sequence,
        );
        self::assertSame(
            1,
            $projectionRow->installation->sequence,
        );
    }

    public function testAbrogationRepository(): void
    {
        $meeting = $this->build->meeting();
        $organ = $this->build->foundOrgan($meeting);
        $abrogation = $this->build->abrogate(
            $meeting,
            $organ,
        );

        $registerRow = $this->findOne(
            RegisterRepository\AbrogationRepository::class,
            Register\Abrogation::class,
            $this->address($abrogation),
        );
        $projectionRow = $this->findOne(
            ProjectionRepository\AbrogationRepository::class,
            Projection\Abrogation::class,
            $this->address($abrogation),
        );

        self::assertNotNull($registerRow);
        self::assertNotNull($projectionRow);
        self::assertSame(
            'TC',
            $registerRow->foundation->abbr,
        );
        self::assertSame(
            'TC',
            $projectionRow->foundation->abbr,
        );
    }

    public function testContinuationRepository(): void
    {
        $meeting = $this->build->meeting();
        $organ = $this->build->foundOrgan($meeting);
        $continuation = new Register\Continuation();
        $continuation->foundation = $organ;
        $this->persistSubDecision(
            $meeting,
            $continuation,
        );

        $registerRow = $this->findOne(
            RegisterRepository\ContinuationRepository::class,
            Register\Continuation::class,
            $this->address($continuation),
        );
        $projectionRow = $this->findOne(
            ProjectionRepository\ContinuationRepository::class,
            Projection\Continuation::class,
            $this->address($continuation),
        );

        self::assertNotNull($registerRow);
        self::assertNotNull($projectionRow);
        self::assertSame(
            'TC',
            $registerRow->foundation->abbr,
        );
        self::assertSame(
            'TC',
            $projectionRow->foundation->abbr,
        );
    }

    public function testOrganRegulationRepository(): void
    {
        $meeting = $this->build->meeting();
        $regulation = $this->build->approveOrganRegulation(
            $meeting,
            '2026-01-01',
            'SFR',
        );

        $registerRow = $this->findOne(
            RegisterRepository\OrganRegulationRepository::class,
            Register\OrganRegulation::class,
            $this->address($regulation),
        );
        $projectionRow = $this->findOne(
            ProjectionRepository\OrganRegulationRepository::class,
            Projection\OrganRegulation::class,
            $this->address($regulation),
        );

        self::assertNotNull($registerRow);
        self::assertNotNull($projectionRow);
        self::assertSame(
            'SFR',
            $registerRow->abbr,
        );
        self::assertSame(
            'SFR',
            $projectionRow->abbr,
        );
        self::assertSame(
            '1.0',
            $projectionRow->version,
        );
    }

    public function testFoundationReferenceRepositoryReturnsTheReferences(): void
    {
        $meeting = $this->build->meeting();
        $organ = $this->build->foundOrgan($meeting);
        $member = $this->build->member();
        $this->build->install(
            $meeting,
            $organ,
            $member,
            InstallationFunctions::Member,
        );

        $registerRows = self::getContainer()
            ->get(RegisterRepository\FoundationReferenceRepository::class)
            ->findAll();
        $projectionRows = self::getContainer()
            ->get(ProjectionRepository\FoundationReferenceRepository::class)
            ->findAll();

        self::assertNotEmpty($registerRows);
        self::assertNotEmpty($projectionRows);
        foreach ($registerRows as $row) {
            self::assertInstanceOf(
                Register\FoundationReference::class,
                $row,
            );
        }

        foreach ($projectionRows as $row) {
            self::assertInstanceOf(
                Projection\FoundationReference::class,
                $row,
            );
        }
    }

    public function testBudgetRepository(): void
    {
        $meeting = $this->build->meeting();
        $budget = $this->build->approveBudget(
            $meeting,
            '2026-01-01',
            'Subdecisionbegroting',
        );

        $registerRow = $this->findOne(
            RegisterRepository\Financial\BudgetRepository::class,
            Register\Financial\Budget::class,
            $this->address($budget),
        );
        $projectionRow = $this->findOne(
            ProjectionRepository\Financial\BudgetRepository::class,
            Projection\Financial\Budget::class,
            $this->address($budget),
        );

        self::assertNotNull($registerRow);
        self::assertNotNull($projectionRow);
        self::assertSame(
            'Subdecisionbegroting',
            $registerRow->name,
        );
        self::assertSame(
            'Subdecisionbegroting',
            $projectionRow->name,
        );
        self::assertTrue($projectionRow->approval);
    }

    public function testStatementRepository(): void
    {
        $meeting = $this->build->meeting();
        $statement = new Register\Financial\Statement();
        $statement->name = 'Subdecisionafrekening';
        $statement->version = '2.0';
        $statement->date = new DateTimeImmutable('2026-01-01');
        $statement->approval = true;
        $statement->changes = false;
        $statement->setMember($this->build->member());
        $this->persistSubDecision(
            $meeting,
            $statement,
        );

        $registerRow = $this->findOne(
            RegisterRepository\Financial\StatementRepository::class,
            Register\Financial\Statement::class,
            $this->address($statement),
        );
        $projectionRow = $this->findOne(
            ProjectionRepository\Financial\StatementRepository::class,
            Projection\Financial\Statement::class,
            $this->address($statement),
        );

        self::assertNotNull($registerRow);
        self::assertNotNull($projectionRow);
        self::assertSame(
            'Subdecisionafrekening',
            $registerRow->name,
        );
        self::assertSame(
            'Subdecisionafrekening',
            $projectionRow->name,
        );
        self::assertFalse($projectionRow->changes);
    }

    public function testMinutesRepository(): void
    {
        $meeting = $this->build->meeting();
        $target = $this->build->meeting();
        $minutes = new Register\Minutes();
        $minutes->setMember($this->build->member());
        $minutes->setTarget($target);
        $minutes->approval = true;
        $minutes->changes = false;
        $this->persistSubDecision(
            $meeting,
            $minutes,
        );

        $registerRow = $this->findOne(
            RegisterRepository\MinutesRepository::class,
            Register\Minutes::class,
            $this->address($minutes),
        );
        $projectionRow = $this->findOne(
            ProjectionRepository\MinutesRepository::class,
            Projection\Minutes::class,
            $this->address($minutes),
        );

        self::assertNotNull($registerRow);
        self::assertNotNull($projectionRow);
        self::assertSame(
            $target->getNumber(),
            $registerRow->getTarget()->getNumber(),
        );
        self::assertSame(
            $target->getNumber(),
            $projectionRow->meeting->number,
        );
        self::assertTrue($projectionRow->approval);
    }

    public function testOtherRepository(): void
    {
        $meeting = $this->build->meeting();
        $other = $this->build->decideFreely(
            $meeting,
            'Een vrije beslissing',
        );

        $registerRow = $this->findOne(
            RegisterRepository\OtherRepository::class,
            Register\Other::class,
            $this->address($other),
        );
        $projectionRow = $this->findOne(
            ProjectionRepository\OtherRepository::class,
            Projection\Other::class,
            $this->address($other),
        );

        self::assertNotNull($registerRow);
        self::assertNotNull($projectionRow);
        self::assertSame(
            'Een vrije beslissing',
            $registerRow->contentNL,
        );
        self::assertSame(
            'Een vrije beslissing',
            $projectionRow->contentNL,
        );
    }

    public function testBoardInstallationRepository(): void
    {
        $meeting = $this->build->meeting();
        $installation = $this->build->installBoard(
            $meeting,
            $this->build->member(),
        );

        $registerRow = $this->findOne(
            RegisterRepository\Board\InstallationRepository::class,
            Register\Board\Installation::class,
            $this->address($installation),
        );
        $projectionRow = $this->findOne(
            ProjectionRepository\Board\InstallationRepository::class,
            Projection\Board\Installation::class,
            $this->address($installation),
        );

        self::assertNotNull($registerRow);
        self::assertNotNull($projectionRow);
        self::assertSame(
            'Voorzitter',
            $registerRow->function->value,
        );
        self::assertSame(
            'Voorzitter',
            $projectionRow->function->value,
        );
    }

    public function testBoardReleaseRepository(): void
    {
        $meeting = $this->build->meeting();
        $installation = $this->build->installBoard(
            $meeting,
            $this->build->member(),
        );
        $release = $this->build->releaseBoard(
            $meeting,
            $installation,
        );

        $registerRow = $this->findOne(
            RegisterRepository\Board\ReleaseRepository::class,
            Register\Board\Release::class,
            $this->address($release),
        );
        $projectionRow = $this->findOne(
            ProjectionRepository\Board\ReleaseRepository::class,
            Projection\Board\Release::class,
            $this->address($release),
        );

        self::assertNotNull($registerRow);
        self::assertNotNull($projectionRow);
        self::assertSame(
            'Voorzitter',
            $registerRow->installation->function->value,
        );
        self::assertSame(
            'Voorzitter',
            $projectionRow->installation->function->value,
        );
    }

    public function testBoardDischargeRepository(): void
    {
        $meeting = $this->build->meeting();
        $installation = $this->build->installBoard(
            $meeting,
            $this->build->member(),
        );
        $discharge = new Register\Board\Discharge();
        $discharge->installation = $installation;
        $this->persistSubDecision(
            $meeting,
            $discharge,
        );

        $registerRow = $this->findOne(
            RegisterRepository\Board\DischargeRepository::class,
            Register\Board\Discharge::class,
            $this->address($discharge),
        );
        $projectionRow = $this->findOne(
            ProjectionRepository\Board\DischargeRepository::class,
            Projection\Board\Discharge::class,
            $this->address($discharge),
        );

        self::assertNotNull($registerRow);
        self::assertNotNull($projectionRow);
        self::assertSame(
            'Voorzitter',
            $registerRow->installation->function->value,
        );
        self::assertSame(
            'Voorzitter',
            $projectionRow->installation->function->value,
        );
    }

    public function testBoardCandidacyRepository(): void
    {
        $meeting = $this->build->meeting();
        $candidacy = new Register\Board\Candidacy();
        $candidacy->boardYear = 2027;
        $this->persistSubDecision(
            $meeting,
            $candidacy,
        );

        $registerRow = $this->findOne(
            RegisterRepository\Board\CandidacyRepository::class,
            Register\Board\Candidacy::class,
            $this->address($candidacy),
        );
        $projectionRow = $this->findOne(
            ProjectionRepository\Board\CandidacyRepository::class,
            Projection\Board\Candidacy::class,
            $this->address($candidacy),
        );

        self::assertNotNull($registerRow);
        self::assertNotNull($projectionRow);
        self::assertSame(
            2027,
            $registerRow->boardYear,
        );
        self::assertSame(
            2027,
            $projectionRow->boardYear,
        );
    }

    public function testBoardCandidateRepository(): void
    {
        $meeting = $this->build->meeting();
        $member = $this->build->member();
        $candidate = new Register\Board\Candidate();
        $candidate->setMember($member);
        $this->persistSubDecision(
            $meeting,
            $candidate,
        );

        $registerRow = $this->findOne(
            RegisterRepository\Board\CandidateRepository::class,
            Register\Board\Candidate::class,
            $this->address($candidate),
        );
        $projectionRow = $this->findOne(
            ProjectionRepository\Board\CandidateRepository::class,
            Projection\Board\Candidate::class,
            $this->address($candidate),
        );

        self::assertNotNull($registerRow);
        self::assertNotNull($projectionRow);
        self::assertSame(
            $member->lidnr,
            $registerRow->getMember()->lidnr,
        );
        self::assertSame(
            $member->lidnr,
            $projectionRow->getMember()->lidnr,
        );
    }

    public function testKeyGrantingRepository(): void
    {
        $meeting = $this->build->meeting();
        $member = $this->build->member();
        $granting = $this->build->grantKey(
            $meeting,
            $member,
        );

        $registerRow = $this->findOne(
            RegisterRepository\Key\GrantingRepository::class,
            Register\Key\Granting::class,
            $this->address($granting),
        );
        $projectionRow = $this->findOne(
            ProjectionRepository\Key\GrantingRepository::class,
            Projection\Key\Granting::class,
            $this->address($granting),
        );

        self::assertNotNull($registerRow);
        self::assertNotNull($projectionRow);
        self::assertSame(
            $member->lidnr,
            $registerRow->getMember()->lidnr,
        );
        self::assertSame(
            $member->lidnr,
            $projectionRow->getMember()->lidnr,
        );
    }

    public function testKeyWithdrawalRepository(): void
    {
        $meeting = $this->build->meeting();
        $member = $this->build->member();
        $granting = $this->build->grantKey(
            $meeting,
            $member,
        );
        $withdrawal = $this->build->withdrawKey(
            $meeting,
            $granting,
        );

        $registerRow = $this->findOne(
            RegisterRepository\Key\WithdrawalRepository::class,
            Register\Key\Withdrawal::class,
            $this->address($withdrawal),
        );
        $projectionRow = $this->findOne(
            ProjectionRepository\Key\WithdrawalRepository::class,
            Projection\Key\Withdrawal::class,
            $this->address($withdrawal),
        );

        self::assertNotNull($registerRow);
        self::assertNotNull($projectionRow);
        self::assertSame(
            $member->lidnr,
            $registerRow->granting->getMember()->lidnr,
        );
        self::assertSame(
            $member->lidnr,
            $projectionRow->granting->getMember()->lidnr,
        );
    }

    public function testMemberWarningRepository(): void
    {
        $meeting = $this->build->meeting();
        $member = $this->build->member();
        $warning = new Register\Member\Warning();
        $warning->setMember($member);
        $this->persistSubDecision(
            $meeting,
            $warning,
        );

        $registerRow = $this->findOne(
            RegisterRepository\Member\WarningRepository::class,
            Register\Member\Warning::class,
            $this->address($warning),
        );
        $projectionRow = $this->findOne(
            ProjectionRepository\Member\WarningRepository::class,
            Projection\Member\Warning::class,
            $this->address($warning),
        );

        self::assertNotNull($registerRow);
        self::assertNotNull($projectionRow);
        self::assertSame(
            $member->lidnr,
            $registerRow->getMember()->lidnr,
        );
        self::assertSame(
            $member->lidnr,
            $projectionRow->getMember()->lidnr,
        );
    }

    public function testMemberSuspensionRepository(): void
    {
        $meeting = $this->build->meeting();
        $member = $this->build->member();
        $suspension = new Register\Member\Suspension();
        $suspension->setMember($member);
        $suspension->since = new DateTimeImmutable('2026-01-01');
        $suspension->until = new DateTimeImmutable('2026-02-01');
        $this->persistSubDecision(
            $meeting,
            $suspension,
        );

        $registerRow = $this->findOne(
            RegisterRepository\Member\SuspensionRepository::class,
            Register\Member\Suspension::class,
            $this->address($suspension),
        );
        $projectionRow = $this->findOne(
            ProjectionRepository\Member\SuspensionRepository::class,
            Projection\Member\Suspension::class,
            $this->address($suspension),
        );

        self::assertNotNull($registerRow);
        self::assertNotNull($projectionRow);
        self::assertSame(
            '2026-02-01',
            $registerRow->until->format('Y-m-d'),
        );
        self::assertSame(
            '2026-02-01',
            $projectionRow->until->format('Y-m-d'),
        );
        self::assertSame(
            $member->lidnr,
            $projectionRow->getMember()->lidnr,
        );
    }

    private function persistSubDecision(
        Meeting $meeting,
        Register $subDecision,
    ): void {
        $decision = $this->build->decision($meeting);
        $subDecision->sequence = 1;
        $subDecision->setDecision($decision);

        $this->register->persist($decision);
        $this->register->persist($subDecision);
        $this->register->flush();
    }

    /**
     * @template T of object
     *
     * @param class-string<T>      $class
     * @param array<string, mixed> $address
     *
     * @return T|null
     */
    private function findOne(
        string $repository,
        string $class,
        array $address,
    ): ?object {
        $repositoryObject = self::getContainer()->get($repository);
        assert($repositoryObject instanceof ObjectRepository);
        $row = $repositoryObject->findOneBy($address);

        return $row instanceof $class
            ? $row
            : null;
    }

    /**
     * @return array{
     *     meeting_type: MeetingTypes,
     *     meeting_number: int,
     *     decision_point: int,
     *     decision_number: int,
     *     sequence: int,
     * }
     */
    private function address(Register $subDecision): array
    {
        return [
            'meeting_type' => $subDecision->getMeetingType(),
            'meeting_number' => $subDecision->getMeetingNumber(),
            'decision_point' => $subDecision->getDecisionPoint(),
            'decision_number' => $subDecision->getDecisionNumber(),
            'sequence' => $subDecision->sequence,
        ];
    }
}
