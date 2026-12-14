<?php

declare(strict_types=1);

namespace App\Service\Application;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

use function fpassthru;
use function is_file;

/**
 * A response for the bytes at a stored path. On local storage the file is passed to Caddy via X-Sendfile (a
 * {@see BinaryFileResponse}); on a non-local adapter the bytes are streamed.
 */
final readonly class StoredFileResponder
{
    public function __construct(
        private FileStorage $fileStorage,
        #[Autowire('%kernel.project_dir%/data')]
        private string $storageRootDir,
    ) {
    }

    public function respond(string $storedPath): Response
    {
        $absolutePath = $this->storageRootDir . '/' . $storedPath;

        if (is_file($absolutePath)) {
            return new BinaryFileResponse($absolutePath);
        }

        $stream = $this->fileStorage->readStream($storedPath);

        return new StreamedResponse(static function () use ($stream): void {
            fpassthru($stream);
        });
    }
}
