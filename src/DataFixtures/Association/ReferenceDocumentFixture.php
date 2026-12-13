<?php

declare(strict_types=1);

namespace App\DataFixtures\Association;

use App\DataFixtures\User\UserFixture;
use App\Entity\Application\Enums\StorageNamespace;
use App\Entity\Association\Meeting;
use App\Entity\Association\MeetingReferenceSelection;
use App\Entity\Association\ReferenceDocument;
use App\Entity\Association\ReferenceDocumentVersion;
use App\Entity\User\User;
use App\Service\Application\FileStorage;
use DateTimeImmutable;
use Doctrine\Bundle\FixturesBundle\Fixture;
use Doctrine\Bundle\FixturesBundle\FixtureGroupInterface;
use Doctrine\Common\DataFixtures\DependentFixtureInterface;
use Doctrine\Persistence\ObjectManager;
use Override;
use RuntimeException;

use function file_put_contents;
use function sprintf;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;

/**
 * A small reference library: a twice-revised document that the complete GMM keeps pinned to its original version
 * while the newer GMMs pin the newest one, and a single-version document selected for the upcoming GMM only.
 */
class ReferenceDocumentFixture extends Fixture implements DependentFixtureInterface, FixtureGroupInterface
{
    public function __construct(private readonly FileStorage $fileStorage)
    {
    }

    #[Override]
    public function load(ObjectManager $manager): void
    {
        $uploader = $this->getReference(
            'user-8000',
            User::class,
        );

        $scenarios = new ReferenceDocument();
        $scenarios->name = 'Scenarios and Procedures';
        $manager->persist($scenarios);

        $scenariosVersions = [];
        foreach (['v3.0', 'v3.1'] as $revision => $label) {
            $version = new ReferenceDocumentVersion();
            $version->setReferenceDocument($scenarios);
            $version->versionLabel = $label;
            $version->path = $this->storePdf('Scenarios and Procedures ' . $label);
            $version->uploadedBy = $uploader;
            $version->uploadedAt = new DateTimeImmutable('-' . (4 - $revision) . ' weeks');

            $manager->persist($version);
            $manager->flush();

            $scenariosVersions[] = $version;
        }

        $this->addReference(
            'reference-document-scenarios',
            $scenarios,
        );

        $definitions = new ReferenceDocument();
        $definitions->name = 'Financial Definition List';
        $manager->persist($definitions);

        $definitionsVersion = new ReferenceDocumentVersion();
        $definitionsVersion->setReferenceDocument($definitions);
        $definitionsVersion->versionLabel = 'v1.0';
        $definitionsVersion->path = $this->storePdf('Financial Definition List v1.0');
        $definitionsVersion->uploadedBy = $uploader;
        $definitionsVersion->uploadedAt = new DateTimeImmutable('-8 weeks');

        $manager->persist($definitionsVersion);
        $manager->flush();

        $this->addReference(
            'reference-document-definitions',
            $definitions,
        );

        // The complete GMM shipped the original version and stays pinned to it; the newer ones pin the newest.
        $this->createSelection(
            $manager,
            'meeting-gmm-complete',
            $scenarios,
            $scenariosVersions[0],
        );
        $this->createSelection(
            $manager,
            'meeting-gmm-processing',
            $scenarios,
            $scenariosVersions[1],
        );
        $this->createSelection(
            $manager,
            'meeting-gmm-upcoming',
            $scenarios,
            $scenariosVersions[1],
        );
        $this->createSelection(
            $manager,
            'meeting-gmm-upcoming',
            $definitions,
            $definitionsVersion,
        );

        $manager->flush();
    }

    /**
     * @return class-string<Fixture>[]
     */
    #[Override]
    public function getDependencies(): array
    {
        return [
            ProjectionReferenceFixture::class,
            UserFixture::class,
        ];
    }

    private function createSelection(
        ObjectManager $manager,
        string $meetingReference,
        ReferenceDocument $document,
        ReferenceDocumentVersion $pinnedVersion,
    ): void {
        $selection = new MeetingReferenceSelection();
        $selection->meeting = $this->getReference(
            $meetingReference,
            Meeting::class,
        );
        $selection->referenceDocument = $document;
        $selection->pinnedVersion = $pinnedVersion;

        $manager->persist($selection);
    }

    private function storePdf(string $marker): string
    {
        $temporaryFile = tempnam(
            sys_get_temp_dir(),
            'fixture-pdf-',
        );

        if (false === $temporaryFile) {
            throw new RuntimeException('Could not create a temporary file for a fixture PDF.');
        }

        file_put_contents(
            $temporaryFile,
            sprintf(
                "%%PDF-1.4\n%% %s\n%%%%EOF\n",
                $marker,
            ),
        );

        try {
            return $this->fileStorage->store(
                StorageNamespace::ReferenceDocument,
                $temporaryFile,
            )->path;
        } finally {
            unlink($temporaryFile);
        }
    }

    /**
     * @return string[]
     */
    #[Override]
    public static function getGroups(): array
    {
        return ['application'];
    }
}
