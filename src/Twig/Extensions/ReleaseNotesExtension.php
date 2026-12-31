<?php

declare(strict_types=1);

namespace App\Twig\Extensions;

use App\Entity\User\User;
use App\Service\Application\ReleaseNotes\ReleaseNotesService;
use App\ViewModel\Application\ReleaseNotes\Release;
use Override;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Exposes the parsed changelog and the member's unseen announcements to the layout, menu and archive.
 */
class ReleaseNotesExtension extends AbstractExtension
{
    public function __construct(
        private readonly ReleaseNotesService $releaseNotes,
    ) {
    }

    /**
     * @return TwigFunction[]
     */
    #[Override]
    public function getFunctions(): array
    {
        return [
            new TwigFunction(
                'unseen_release_notes',
                $this->unseen(...),
            ),
        ];
    }

    /**
     * Releases with highlights this member has not seen yet, for the menu badge and the one-time overview.
     *
     * @return list<Release>
     */
    public function unseen(?User $user): array
    {
        if (null === $user) {
            return [];
        }

        return $this->releaseNotes->unseenReleases($user);
    }
}
