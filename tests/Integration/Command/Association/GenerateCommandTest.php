<?php

declare(strict_types=1);

namespace App\Tests\Integration\Command\Association;

use App\Command\Association\GenerateCommand;
use App\Entity\Association\Address;
use App\Entity\Association\BoardMember;
use App\Entity\Association\Decision;
use App\Entity\Association\Keyholder;
use App\Entity\Association\MailingList;
use App\Entity\Association\MailingListMember;
use App\Entity\Association\Meeting;
use App\Entity\Association\Member;
use App\Entity\Association\Organ;
use App\Entity\Association\OrganMember;
use App\Entity\Association\SubDecision;
use App\Entity\Register\Enums\InstallationFunctions;
use App\Tests\Support\RegisterBuilder;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ManyToManyOwningSideMapping;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;

use function array_keys;
use function sprintf;

/**
 * `app:decision:generate` rebuilds the projection by replaying the register, and is what repairs it when it has
 * drifted. Two things have to hold for that to be a repair rather than a second kind of drift: replaying must not
 * change a projection that is already correct, and a projection rebuilt from nothing must come out the same as the
 * one the listeners wrote as the register was written.
 */
#[CoversClass(GenerateCommand::class)]
class GenerateCommandTest extends KernelTestCase
{
    /**
     * What the replay owns. The web connection contains the whole site besides, and the decision entities that are
     * not derived from the register (meeting documents, organ information, the activity log) are among them, so the
     * projection has to be named rather than taken to be everything the connection contains.
     */
    private const array PROJECTED_ENTITIES = [
        Address::class,
        BoardMember::class,
        Decision::class,
        Keyholder::class,
        MailingList::class,
        MailingListMember::class,
        Meeting::class,
        Member::class,
        Organ::class,
        OrganMember::class,
        SubDecision::class,
    ];

    private EntityManagerInterface $projection;
    private RegisterBuilder $build;

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();

        $register = self::getContainer()->get(EntityManagerInterface::class);
        $projection = self::getContainer()->get('doctrine')->getManager('application');
        self::assertInstanceOf(
            EntityManagerInterface::class,
            $projection,
        );

        $this->projection = $projection;
        $this->build = new RegisterBuilder($register);

        $this->aRegisterWorthProjecting();
    }

    public function testReplayingAProjectionThatIsAlreadyCorrectChangesNothing(): void
    {
        $before = $this->projectedRowCounts();

        $this->replay();

        self::assertSame(
            $before,
            $this->projectedRowCounts(),
        );
    }

    /**
     * The listeners and the replay are two implementations of the same projection, and this is the only thing that
     * checks they agree.
     */
    public function testAProjectionRebuiltFromNothingMatchesTheOneTheListenersWrote(): void
    {
        $listenersWrote = $this->projectedRowCounts();

        $this->emptyTheProjection();

        self::assertNotSame(
            $listenersWrote,
            $this->projectedRowCounts(),
            'the projection was not emptied',
        );

        $this->replay();

        self::assertSame(
            $listenersWrote,
            $this->projectedRowCounts(),
        );
    }

    /**
     * Enough of a register that the replay has every derived table to fill: an organ, someone in it, and a key.
     */
    private function aRegisterWorthProjecting(): void
    {
        $meeting = $this->build->meeting();
        $foundation = $this->build->foundOrgan(
            $meeting,
            'RPL',
            'Replaycommissie',
        );
        $member = $this->build->member();

        $this->build->install(
            $meeting,
            $foundation,
            $member,
            InstallationFunctions::Member,
        );
        $this->build->grantKey(
            $this->build->meeting(),
            $member,
        );
    }

    private function replay(): void
    {
        $kernel = self::$kernel;
        self::assertNotNull($kernel);

        $tester = new CommandTester(new Application($kernel)->find('app:decision:generate'));

        self::assertSame(
            0,
            $tester->execute(
                [],
                ['verbosity' => OutputInterface::VERBOSITY_QUIET],
            ),
        );

        // The replay rewrote every projected row, so what this manager still contains describes a projection that
        // has since been thrown away and built again.
        $this->projection->clear();
    }

    /**
     * @return array<class-string, int>
     */
    private function projectedRowCounts(): array
    {
        $counts = [];

        foreach (self::PROJECTED_ENTITIES as $entity) {
            $counts[$entity] = $this->projection->getRepository($entity)->count([]);
        }

        return $counts;
    }

    private function emptyTheProjection(): void
    {
        $connection = $this->projection->getConnection();

        // DELETE rather than TRUNCATE: TRUNCATE commits, which would end the transaction the test is wrapped in and
        // leave the projection empty for everything that runs after this. The keys are lifted for the duration
        // instead of deleting in dependency order, because the projection is a graph and no order over it satisfies
        // every constraint.
        $connection->executeStatement('SET session_replication_role = replica');

        try {
            foreach ($this->projectedTables() as $table) {
                // Unquoted: PostgreSQL folds the name to the lowercase the migration created, and none of the
                // projection's tables needed quoting in the first place.
                $connection->executeStatement(sprintf('DELETE FROM %s', $table));
            }
        } finally {
            $connection->executeStatement('SET session_replication_role = origin');
        }

        $this->projection->clear();
    }

    /**
     * The tables behind {@see self::PROJECTED_ENTITIES}, taken from the mapping so that a renamed table or an added
     * subclass does not quietly leave rows behind.
     *
     * @return string[]
     */
    private function projectedTables(): array
    {
        $tables = [];

        foreach (self::PROJECTED_ENTITIES as $entity) {
            $metadata = $this->projection->getClassMetadata($entity);
            $tables[$metadata->getTableName()] = true;

            foreach ($metadata->associationMappings as $association) {
                if (!$association instanceof ManyToManyOwningSideMapping) {
                    continue;
                }

                $tables[$association->joinTable->name] = true;
            }
        }

        return array_keys($tables);
    }
}
