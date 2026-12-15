<?php

declare(strict_types=1);

namespace App\DataFixtures\Association;

use App\DataFixtures\User\UserFixture;
use App\Entity\Application\Enums\StorageNamespace;
use App\Entity\Association\Meeting;
use App\Entity\Association\MeetingMinutes;
use App\Entity\Association\MeetingMinutesVersion;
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
 * Minutes on the complete GMM with a revision; the newest past GMM has neither minutes nor decisions and shows as
 * still being processed.
 */
class MeetingMinutesFixture extends Fixture implements DependentFixtureInterface, FixtureGroupInterface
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

        $meeting = $this->getReference(
            'meeting-gmm-complete',
            Meeting::class,
        );

        $minutes = new MeetingMinutes();
        $minutes->setMeeting($meeting);

        $manager->persist($minutes);

        foreach (['v1.0', 'v1.1'] as $revision => $label) {
            $version = new MeetingMinutesVersion();
            $version->setMinutes($minutes);
            $version->versionLabel = $label;
            $version->path = $this->storePdf(
                'Minutes GMM ' . $label,
                $meeting,
            );
            $version->uploadedBy = $uploader;
            $version->uploadedAt = new DateTimeImmutable('-' . (2 - $revision) . ' days');

            $manager->persist($version);
            $manager->flush();
        }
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

    private function storePdf(
        string $marker,
        Meeting $meeting,
    ): string {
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
                StorageNamespace::MeetingMinutes,
                $temporaryFile,
                $meeting->getStorageScope(),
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
