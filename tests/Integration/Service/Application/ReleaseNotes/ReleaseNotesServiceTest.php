<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service\Application\ReleaseNotes;

use App\DataFixtures\User\UserReleaseSeenFixture;
use App\Entity\User\User;
use App\Entity\User\UserReleaseSeen;
use App\Repository\User\UserReleaseSeenRepository;
use App\Service\Application\ReleaseNotes\ChangelogParser;
use App\Service\Application\ReleaseNotes\ReleaseNotesService;
use App\Tests\Integration\DatabaseTestCase;
use Override;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

use function array_map;
use function file_put_contents;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;

final class ReleaseNotesServiceTest extends DatabaseTestCase
{
    private ?string $temporaryChangelog = null;

    #[Override]
    protected function tearDown(): void
    {
        if (null !== $this->temporaryChangelog) {
            unlink($this->temporaryChangelog);
        }

        parent::tearDown();
    }

    public function testUnseenFilteringBySeenState(): void
    {
        $path = $this->temporaryChangelog();
        $repository = $this->entityManager->getRepository(UserReleaseSeen::class);
        self::assertInstanceOf(
            UserReleaseSeenRepository::class,
            $repository,
        );

        $service = new ReleaseNotesService(
            new ChangelogParser(
                $path,
                new ArrayAdapter(),
            ),
            $repository,
            $this->entityManager,
        );

        $user = $this->user(UserReleaseSeenFixture::UNSEEN_MEMBER);

        self::assertCount(
            4,
            $service->releases(),
        );
        self::assertCount(
            3,
            $service->highlightedReleases(),
        );
        self::assertSame(
            [
                'v1.4.0',
                'v1.2.0',
                'v1.1.0',
            ],
            array_map(
                static fn ($release): string => $release->version,
                $service->unseenReleases($user),
            ),
        );

        $service->markSeen($user);
        self::assertSame(
            [],
            $service->unseenReleases($user),
        );

        $service->markSeen($user);
        self::assertSame(
            [],
            $service->unseenReleases($user),
        );
        self::assertCount(
            3,
            $repository->findBy(['user' => $user]),
        );
    }

    private function temporaryChangelog(): string
    {
        $path = tempnam(
            sys_get_temp_dir(),
            'radix-changelog-',
        );
        self::assertNotFalse($path);
        $this->temporaryChangelog = $path;

        $content = <<<'MD'
## radix

### [v1.4.0](https://example.test/v1.4.0) (2026-08-01)

#### Added
* Later highlighted change. <!-- highlight -->

### [v1.3.0](https://example.test/v1.3.0) (2026-07-01)

#### Fixed
* A release without highlights.

### [v1.2.0](https://example.test/v1.2.0) (2026-06-01)

#### Added
* Highlighted change after activation. <!-- highlight -->

### [v1.1.0](https://example.test/v1.1.0) (2026-01-01)

#### Added
* Highlighted change before activation. <!-- highlight -->

## GEWISWEB
MD;

        self::assertNotFalse(file_put_contents($path, $content));

        return $path;
    }

    private function user(int $lidnr): User
    {
        $user = $this->entityManager->getRepository(User::class)->find($lidnr);
        self::assertInstanceOf(
            User::class,
            $user,
        );

        return $user;
    }
}
