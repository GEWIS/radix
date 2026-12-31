<?php

declare(strict_types=1);

namespace App\Twig\Components\Application;

use App\Service\Application\ReleaseNotes\ReleaseNotesService;
use App\ViewModel\Application\ReleaseNotes\Release;
use Override;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveProp;

use function array_slice;
use function count;

/**
 * The archive on the release notes page: the releases in pages of five, each one behind a "Show more" toggle.
 */
#[AsLiveComponent(
    name: 'Application:ReleaseNotesOverview',
    template: 'components/Application/ReleaseNotesOverview.html.twig',
)]
final class ReleaseNotesOverview extends AbstractInfiniteScrollOverview
{
    public const int STEP = 5;

    #[LiveProp]
    public int $limit = self::STEP;

    public function __construct(
        private readonly ReleaseNotesService $releaseNotes,
    ) {
    }

    /**
     * @return list<Release>
     */
    public function getReleases(): array
    {
        return array_slice(
            $this->releaseNotes->releases(),
            0,
            $this->limit,
        );
    }

    #[Override]
    public function hasMore(): bool
    {
        return count($this->releaseNotes->releases()) > $this->limit;
    }

    #[Override]
    protected function stepSize(): int
    {
        return self::STEP;
    }
}
