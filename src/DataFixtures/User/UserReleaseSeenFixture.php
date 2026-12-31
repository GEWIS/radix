<?php

declare(strict_types=1);

namespace App\DataFixtures\User;

use App\Entity\User\User;
use App\Entity\User\UserReleaseSeen;
use App\Service\Application\ReleaseNotes\ReleaseNotesService;
use DateTimeImmutable;
use Doctrine\Bundle\FixturesBundle\Fixture;
use Doctrine\Bundle\FixturesBundle\FixtureGroupInterface;
use Doctrine\Common\DataFixtures\DependentFixtureInterface;
use Doctrine\Persistence\ObjectManager;
use Override;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Keeps the release-notes overview out of the browser tests, which are not about that overview.
 *
 * In the test seed every member except {@see self::UNSEEN_MEMBER} has seen every highlighted release, so the overview
 * does not cover the pages the tests work on. That one member stays unseen so the release-notes browser test can
 * exercise the server-rendered overview. The development seed is left alone, where the overview still appears for the
 * seeded account.
 */
final class UserReleaseSeenFixture extends Fixture implements DependentFixtureInterface, FixtureGroupInterface
{
    public const int UNSEEN_MEMBER = 8099;

    public function __construct(
        private readonly ReleaseNotesService $releaseNotes,
        #[Autowire('%kernel.environment%')]
        private readonly string $environment,
    ) {
    }

    #[Override]
    public function load(ObjectManager $manager): void
    {
        if ('test' !== $this->environment) {
            return;
        }

        $releases = $this->releaseNotes->highlightedReleases();
        if ([] === $releases) {
            return;
        }

        $seenAt = new DateTimeImmutable();
        foreach ($manager->getRepository(User::class)->findAll() as $user) {
            if (self::UNSEEN_MEMBER === $user->lidnr) {
                continue;
            }

            foreach ($releases as $release) {
                $manager->persist(new UserReleaseSeen(
                    $user,
                    $release->version,
                    $seenAt,
                ));
            }
        }

        $manager->flush();
    }

    /**
     * @return array<array-key, class-string<Fixture>>
     */
    #[Override]
    public function getDependencies(): array
    {
        return [
            UserFixture::class,
        ];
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
