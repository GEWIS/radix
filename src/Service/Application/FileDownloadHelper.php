<?php

declare(strict_types=1);

namespace App\Service\Application;

use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;

/**
 * Builds a download {@see Response} for a stored file with a `Content-Disposition: attachment` and a caller-chosen
 * download filename (the original name, kept in the DB, not the content-addressed storage name). Reusable across photo
 * downloads and future PDF endpoints (meeting documents, exams). The bytes themselves come from
 * {@see StoredFileResponder}.
 */
final readonly class FileDownloadHelper
{
    public function __construct(
        private StoredFileResponder $storedFileResponder,
    ) {
    }

    public function download(
        string $storedPath,
        string $downloadFilename,
        ?string $contentType = null,
        bool $attachment = true,
    ): Response {
        $response = $this->storedFileResponder->respond($storedPath);

        if (null !== $contentType) {
            $response->headers->set(
                'Content-Type',
                $contentType,
            );
        }

        $response->headers->set(
            'Content-Disposition',
            HeaderUtils::makeDisposition(
                $attachment ? HeaderUtils::DISPOSITION_ATTACHMENT : HeaderUtils::DISPOSITION_INLINE,
                $downloadFilename,
            ),
        );

        return $response;
    }
}
