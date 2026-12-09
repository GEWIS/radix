<?php

declare(strict_types=1);

namespace App\Service\Career;

use App\Entity\Application\Enums\ImageProfile;
use App\Entity\Application\Enums\StorageNamespace;
use App\Service\Application\AbstractContentImageStore;
use Override;

/**
 * The images embedded in a company's or vacancy's description, filed under the company that shows them, so they
 * cannot be reused across companies.
 */
final readonly class CompanyContentImageStore extends AbstractContentImageStore
{
    #[Override]
    public function imageProfile(): ImageProfile
    {
        return ImageProfile::CompanyContentImage;
    }

    #[Override]
    protected function namespace(): StorageNamespace
    {
        return StorageNamespace::CompanyContentImage;
    }

    #[Override]
    protected function topicPrefix(): string
    {
        return 'career/content-images';
    }

    #[Override]
    protected function pendingDirectory(): string
    {
        // The content directory of the pending scope sits one level below its runs.
        return $this->parentDirectory(
            $this->directory(
                self::PENDING,
            ),
        );
    }

    #[Override]
    protected function runDirectory(
        string $path,
    ): string {
        // A file sits two directories below its run: {run}/content/{file}.
        return $this->parentDirectory(
            $this->parentDirectory(
                $path,
            ),
        );
    }

    #[Override]
    protected function deletePendingArea(
        string $from,
    ): void {
        $this->fileStorage->deleteDirectory($from);
        // The run directory contains nothing but the content directory, so it goes with it.
        $this->fileStorage->deleteDirectory(
            $this->parentDirectory($from),
        );
    }
}
