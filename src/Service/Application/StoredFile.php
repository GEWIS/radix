<?php

declare(strict_types=1);

namespace App\Service\Application;

/**
 * The result of storing a file through {@see FileStorage}: the stored path and whether the write was skipped. The
 * content hash remains internal to {@see FileStorage}, which derives the path from it.
 */
final readonly class StoredFile
{
    public function __construct(
        /** The stored path relative to the storage root, for example `photos/albums/ab/ab34f0.jpg`. */
        public string $path,
        /**
         * Whether the content already existed under this path and the write was skipped (content-addressed
         * de-duplication). `false` means the bytes were freshly written.
         */
        public bool $deduplicated,
    ) {
    }
}
