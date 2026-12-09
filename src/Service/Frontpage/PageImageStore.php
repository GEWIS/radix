<?php

declare(strict_types=1);

namespace App\Service\Frontpage;

use App\Entity\Application\Enums\ImageProfile;
use App\Entity\Application\Enums\StorageNamespace;
use App\Service\Application\AbstractContentImageStore;
use Override;

/**
 * The images of custom pages, filed under the page that shows them.
 */
final readonly class PageImageStore extends AbstractContentImageStore
{
    #[Override]
    public function imageProfile(): ImageProfile
    {
        return ImageProfile::PageImage;
    }

    public function removeAll(
        string $scope,
    ): void {
        $directory = $this->directory($scope);

        foreach ($this->fileStorage->listFiles($directory) as $path) {
            if (!$this->fileStorage->remove($path)) {
                continue;
            }

            $this->variantGenerator->purge($path);
            $this->settle($path);
        }

        $this->fileStorage->deleteDirectory($directory);
    }

    #[Override]
    protected function namespace(): StorageNamespace
    {
        return StorageNamespace::PageImage;
    }

    #[Override]
    protected function topicPrefix(): string
    {
        return 'frontpage/page-images';
    }

    #[Override]
    protected function pendingDirectory(): string
    {
        return $this->directory(
            self::PENDING,
        );
    }

    #[Override]
    protected function runDirectory(
        string $path,
    ): string {
        return $this->parentDirectory($path);
    }
}
