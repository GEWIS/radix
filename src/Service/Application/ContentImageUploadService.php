<?php

declare(strict_types=1);

namespace App\Service\Application;

use App\Entity\Application\Enums\ImageVariant;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The upload half of the image browsers, shared by the page and career editors: the file check, the store call and
 * the served URL are the same everywhere. The refusal messages name what the image belongs to (a page or a company),
 * so the caller translates them and passes them in.
 */
final readonly class ContentImageUploadService
{
    public function __construct(
        private ImageUrlBuilder $imageUrlBuilder,
        private TranslatorInterface $translator,
    ) {
    }

    public function upload(
        AbstractContentImageStore $store,
        mixed $uploadedFile,
        ?string $scope,
        string $unknownScopeMessage,
        string $unusableFileMessage,
    ): JsonResponse {
        if (!$uploadedFile instanceof UploadedFile) {
            return new JsonResponse(
                [
                    'error' => $this->translator->trans('No image was uploaded.'),
                ],
                Response::HTTP_BAD_REQUEST,
            );
        }

        if (null === $scope) {
            return new JsonResponse(
                [
                    'error' => $unknownScopeMessage,
                ],
                Response::HTTP_BAD_REQUEST,
            );
        }

        try {
            $stored = $store->store(
                $uploadedFile->getPathname(),
                $scope,
            );
        } catch (FileStorageException) {
            return new JsonResponse(
                [
                    'error' => $unusableFileMessage,
                ],
                Response::HTTP_BAD_REQUEST,
            );
        }

        return new JsonResponse(
            [
                // The widest variant an editor places an image at.
                'url' => $this->imageUrlBuilder->url(
                    $stored->path,
                    ImageVariant::W1280,
                ),
            ],
        );
    }
}
