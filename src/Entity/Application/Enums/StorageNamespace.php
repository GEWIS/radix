<?php

declare(strict_types=1);

namespace App\Entity\Application\Enums;

use InvalidArgumentException;

use function array_any;
use function in_array;
use function sprintf;
use function str_contains;
use function str_ends_with;
use function str_starts_with;

/**
 * The domains that {@see \App\Service\Application\FileStorage} stores files for. Each case maps a domain onto its
 * directory prefix under the storage root (`data/`), the whitelist of MIME types and the maximum file size accepted
 * for it, and whether it is private (needs an authenticated, signed request to serve). Photo and company namespaces are
 * scoped per owning entity (album or company), which also keeps their directories bounded and means the same bytes in
 * two albums never share one stored file. Page images are scoped the same way but only once the page they belong to
 * exists; see {@see withOptionalScope()}.
 *
 * The backing values are stable machine keys, never part of a URL; the URL always contains the full stored path.
 */
enum StorageNamespace: string
{
    /** Album photo originals, scoped per album (members-only). */
    case PhotoOriginal = 'photo-original';

    /** Generated album cover mosaics, scoped per album (members-only, like the album photos they are built from). */
    case PhotoCover = 'photo-cover';

    /** The current photo of the week, copied out of its album so the anonymous frontpage can serve it (public). */
    case PhotoWeekly = 'photo-weekly';

    /** Company logos and banner-package images, scoped per company (public). */
    case CompanyImage = 'company-image';

    /** Images embedded in a company's or vacancy's description, scoped per company once one exists (public). */
    case CompanyContentImage = 'company-content-image';

    /** Vacancy attachments (PDFs), scoped per company (public). */
    case CompanyAttachment = 'company-attachment';

    /** Organ cover and thumbnail images (public). */
    case OrganImage = 'organ-image';

    /** The share cards drawn for activities (public). */
    case ActivityShareImage = 'activity-share-image';

    /** Images embedded in custom pages/markdown, scoped per page once one exists (public). */
    case PageImage = 'page-image';

    /** Meeting document versions (PDFs, members-only). */
    case MeetingDocument = 'meeting-document';

    /** Meeting minutes versions (PDFs, members-only). */
    case MeetingMinutes = 'meeting-minutes';

    /** Reference document versions from the association-wide library (PDFs, members-only). */
    case ReferenceDocument = 'reference-document';

    /** Uploaded exams and summaries, scoped per course (PDFs, never served directly). */
    case EducationDocument = 'education-document';

    /** The rasterized pages a course document is rebuilt from, scoped per document (never served directly). */
    case EducationDocumentPage = 'education-document-page';

    /** A watermarked course document built for one download, deleted once collected or expired. */
    case EducationDownload = 'education-download';

    /** The uploads of a write that was refused for want of a sudo grant, scoped per stash and never served. */
    case SudoStash = 'sudo-stash';

    private const int MEGABYTE = 1024 * 1024;

    /** What makes a scope a path rather than the single segment {@see requireScope()} requires it to be. */
    private const array PATH_SEPARATORS = [
        '/',
        '\\',
        '..',
    ];

    /**
     * The directory prefix (no leading or trailing slash) this namespace stores into, relative to the storage root.
     * Scoped namespaces (photos per album, company assets per company, meeting documents and minutes per meeting)
     * require a non-empty $scope; the others reject one.
     */
    public function directory(?string $scope = null): string
    {
        return match ($this) {
            self::PhotoOriginal => sprintf(
                'photos/albums/%s',
                $this->requireScope($scope),
            ),
            self::PhotoCover => sprintf(
                'photos/covers/%s',
                $this->requireScope($scope),
            ),
            self::PhotoWeekly => $this->rejectScope(
                $scope,
                'photos/weekly',
            ),
            self::OrganImage => $this->rejectScope(
                $scope,
                'organs/images',
            ),
            self::ActivityShareImage => $this->rejectScope(
                $scope,
                'activities/share',
            ),
            self::PageImage => $this->withOptionalScope(
                $scope,
                'pages/images',
            ),
            self::CompanyImage => sprintf(
                'career/%s/images',
                $this->requireScope($scope),
            ),
            self::CompanyContentImage => $this->withContentScope(
                $scope,
            ),
            self::CompanyAttachment => sprintf(
                'career/%s/attachments',
                $this->requireScope($scope),
            ),
            self::MeetingDocument => sprintf(
                'meetings/%s/documents',
                $this->requireScope($scope),
            ),
            self::MeetingMinutes => sprintf(
                'meetings/%s/minutes',
                $this->requireScope($scope),
            ),
            self::ReferenceDocument => $this->rejectScope(
                $scope,
                'meetings/reference',
            ),
            self::EducationDocument => sprintf(
                'education/courses/%s',
                $this->requireScope($scope),
            ),
            self::EducationDocumentPage => sprintf(
                'education/pages/%s',
                $this->requireScope($scope),
            ),
            self::EducationDownload => $this->rejectScope(
                $scope,
                'education/downloads',
            ),
            self::SudoStash => sprintf(
                'sudo-stash/%s',
                $this->requireScope($scope),
            ),
        };
    }

    /**
     * Whether {@see directory()} needs a scope: photos are scoped per album, company assets per company, meeting
     * documents and minutes per meeting, course documents per course and their rendered pages per document. The
     * reference library is association-wide and watermarked downloads are short-lived, so both stay unscoped.
     */
    public function requiresScope(): bool
    {
        return match ($this) {
            self::PhotoOriginal,
            self::PhotoCover,
            self::CompanyImage,
            self::CompanyContentImage,
            self::CompanyAttachment,
            self::MeetingDocument,
            self::MeetingMinutes,
            self::EducationDocument,
            self::EducationDocumentPage,
            self::SudoStash => true,
            default => false,
        };
    }

    /**
     * Whether serving a file from this namespace requires an authenticated, signature-validated request. Album photos
     * and their generated covers are member-only (a cover is a mosaic of members-only photos), as are all meeting
     * files; the weekly photo copy, career, organ and page assets are public and immutably cacheable.
     *
     * Everything under education is private, and the three of them are never served through the image route at all:
     * an uploaded course document and its rendered pages only ever leave the server as a freshly watermarked download.
     */
    public function isPrivate(): bool
    {
        return match ($this) {
            self::PhotoOriginal,
            self::PhotoCover,
            self::MeetingDocument,
            self::MeetingMinutes,
            self::ReferenceDocument,
            self::EducationDocument,
            self::EducationDocumentPage,
            self::EducationDownload,
            self::SudoStash => true,
            default => false,
        };
    }

    /**
     * The MIME types accepted for this namespace. Attachments are PDFs; everything else is a small set of raster image
     * formats (SVG is deliberately excluded because it can contain active content).
     *
     * @return non-empty-list<string>
     */
    public function allowedMimeTypes(): array
    {
        return match ($this) {
            self::CompanyAttachment,
            self::MeetingDocument,
            self::MeetingMinutes,
            self::ReferenceDocument,
            self::EducationDocument,
            self::EducationDownload => ['application/pdf'],
            self::EducationDocumentPage => ['image/jpeg'],
            default => [
                'image/jpeg',
                'image/png',
                'image/webp',
                'image/avif',
                'image/heic',
                'image/heif',
            ],
        };
    }

    /**
     * The maximum size, in bytes, accepted for a file in this namespace.
     *
     * @return positive-int
     */
    public function maxFileSizeBytes(): int
    {
        return 32 * self::MEGABYTE;
    }

    /**
     * Whether the given MIME type is accepted for this namespace.
     */
    public function acceptsMimeType(string $mimeType): bool
    {
        // A stash is written as it was received, because which types are accepted depends on the action the write
        // was addressed to and that action has not run yet. It applies its own namespace on the replay, so nothing
        // reaches storage for good without the check it would have had. Refusing every type here keeps the stash out
        // of store(), which is the path that would otherwise accept it on this list.
        if (self::SudoStash === $this) {
            return false;
        }

        return in_array(
            $mimeType,
            $this->allowedMimeTypes(),
            true,
        );
    }

    /**
     * The scope is optional, because the files the old website left were never filed under a page and are still
     * served from the unscoped directory.
     */
    private function withOptionalScope(
        ?string $scope,
        string $directory,
    ): string {
        if (
            null === $scope
            || '' === $scope
        ) {
            return $directory;
        }

        return sprintf(
            '%s/%s',
            $directory,
            $scope,
        );
    }

    /**
     * Company content images are stored under the company whose descriptions show them. While that company is still
     * being created it has no id, and its uploads are stored under the run of the creation flow instead; the claim
     * moves them under the company once it exists. The scope is a company id or `pending/{run}`, both derived by the
     * caller from an id or a validated run.
     */
    private function withContentScope(?string $scope): string
    {
        if (
            null === $scope
            || '' === $scope
        ) {
            throw new InvalidArgumentException(
                sprintf(
                    'Storage namespace "%s" requires a scope.',
                    $this->value,
                ),
            );
        }

        // A scope names one directory: a company, or the pending directory of one creation run. A dot segment or a
        // backslash would point at a directory of another namespace, or of none, and a slash at either end would
        // name the directory itself rather than a file inside it.
        if (
            str_contains(
                $scope,
                '\\',
            )
            || str_contains(
                $scope,
                '..',
            )
            || str_contains(
                $scope,
                '//',
            )
            || str_starts_with(
                $scope,
                '/',
            )
            || str_ends_with(
                $scope,
                '/',
            )
        ) {
            throw new InvalidArgumentException(
                sprintf(
                    'Storage namespace "%s" was given a scope that is a path: "%s".',
                    $this->value,
                    $scope,
                ),
            );
        }

        return sprintf(
            'career/%s/content',
            $scope,
        );
    }

    private function requireScope(?string $scope): string
    {
        if (
            null === $scope
            || '' === $scope
        ) {
            throw new InvalidArgumentException(
                sprintf(
                    'Storage namespace "%s" requires a scope.',
                    $this->value,
                ),
            );
        }

        // A scope names one entity: an album, a company, a meeting, a course. It is a segment of the path and never
        // a path itself, so a separator or a dot segment in it would address a directory of another namespace, or of
        // none. Every caller derives one from an id, so this only ever applies to one that reaches here from a
        // request.
        if (
            array_any(
                self::PATH_SEPARATORS,
                static fn (string $separator): bool => str_contains(
                    $scope,
                    $separator,
                ),
            )
        ) {
            throw new InvalidArgumentException(
                sprintf(
                    'Storage namespace "%s" was given a scope that is a path: "%s".',
                    $this->value,
                    $scope,
                ),
            );
        }

        return $scope;
    }

    private function rejectScope(
        ?string $scope,
        string $directory,
    ): string {
        if (null !== $scope) {
            throw new InvalidArgumentException(
                sprintf(
                    'Storage namespace "%s" does not accept a scope.',
                    $this->value,
                ),
            );
        }

        return $directory;
    }
}
