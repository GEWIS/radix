<?php

declare(strict_types=1);

namespace App\Controller\Association;

use App\Entity\User\User;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

use function assert;
use function trim;

/**
 * The XHR convention document uploads share: a version label that falls back to a suggestion when the request does
 * not provide one, the acting user, and the 422 JSON error the upload endpoints return. Users of this trait inject
 * {@see VersionLabelSuggester} as `$versionLabelSuggester`.
 */
trait HandlesDocumentVersionUploadTrait
{
    private function versionLabel(Request $request): string
    {
        $label = trim($request->request->getString('versionLabel'));

        return '' === $label
            ? $this->versionLabelSuggester->suggest(null)
            : $label;
    }

    private function actor(): User
    {
        $user = $this->getUser();
        assert($user instanceof User);

        return $user;
    }

    private function uploadError(string $message): JsonResponse
    {
        return new JsonResponse(
            ['error' => $message],
            Response::HTTP_UNPROCESSABLE_ENTITY,
        );
    }
}
