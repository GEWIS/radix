<?php

declare(strict_types=1);

namespace App\Service\Application\ReleaseNotes;

use App\Entity\User\User;
use App\Repository\User\UserReleaseSeenRepository;
use App\ViewModel\Application\ReleaseNotes\Release;
use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

use function array_filter;
use function array_values;

/**
 * Combines the parsed changelog with what a member has seen.
 */
final readonly class ReleaseNotesService
{
    public function __construct(
        private ChangelogParser $parser,
        private UserReleaseSeenRepository $seenRepository,
        #[Autowire(service: 'doctrine.orm.application_entity_manager')]
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * Every release using the canonical format, newest first.
     *
     * @return list<Release>
     */
    public function releases(): array
    {
        return $this->parser->parse();
    }

    /**
     * Releases with at least one highlighted bullet, newest first.
     *
     * @return list<Release>
     */
    public function highlightedReleases(): array
    {
        return array_values(array_filter(
            $this->releases(),
            static fn (Release $release): bool => $release->hasHighlights(),
        ));
    }

    /**
     * Releases with highlights this member has not seen yet.
     *
     * @return list<Release>
     */
    public function unseenReleases(User $user): array
    {
        $highlighted = $this->highlightedReleases();
        if ([] === $highlighted) {
            return [];
        }

        $seen = $this->seenRepository->findSeenReleaseIds($user);

        return array_values(array_filter(
            $highlighted,
            static fn (Release $release): bool => !isset($seen[$release->version]),
        ));
    }

    /**
     * Marks every unseen release as seen for the given member.
     */
    public function markSeen(User $user): void
    {
        $unseen = $this->unseenReleases($user);
        if ([] === $unseen) {
            return;
        }

        $connection = $this->entityManager->getConnection();
        $now = new DateTimeImmutable();

        foreach ($unseen as $release) {
            // Another tab can mark the same release at the same time, so let the database ignore the conflict.
            $connection->executeStatement(
                'INSERT INTO UserReleaseSeen (releaseId, seenAt, user_id) '
                . 'VALUES (:releaseId, :seenAt, :user) '
                . 'ON CONFLICT (user_id, releaseId) DO NOTHING',
                [
                    'releaseId' => $release->version,
                    'seenAt' => $now,
                    'user' => $user->lidnr,
                ],
                [
                    'releaseId' => Types::STRING,
                    'seenAt' => Types::DATETIME_IMMUTABLE,
                    'user' => Types::INTEGER,
                ],
            );
        }
    }
}
