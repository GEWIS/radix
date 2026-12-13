<?php

declare(strict_types=1);

namespace App\Service\Photo;

use App\Entity\Application\Enums\ImageProfile;
use App\Entity\Application\Enums\StorageNamespace;
use App\Entity\Photo\Album;
use App\Entity\Photo\Photo;
use App\Message\Photo\GenerateAlbumCoverMessage;
use App\Message\Photo\ProcessImageVariantsMessage;
use App\Repository\Photo\PhotoRepository;
use App\Service\Application\FileStorage;
use App\Service\Application\ImageManagerProvider;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Messenger\MessageBusInterface;
use Throwable;

use function file_get_contents;
use function getimagesize;
use function intval;
use function max;
use function min;
use function strval;

/**
 * Stores uploaded photos into an album, one at a time so a single bad file never aborts the batch. Each file is
 * validated (a real image), content-addressed into storage (which de-duplicates), skipped if the album already contains
 * the same bytes, and, only once its Photo is committed, queued for variant generation. After the batch the album cover
 * is queued for regeneration once.
 *
 * Aspect ratio comes from the image header; the remaining metadata (capture time, camera, GPS, ...) is read from the
 * original's EXIF, falling back to the upload time when the image has none.
 */
final readonly class PhotoUploadService
{
    public function __construct(
        private FileStorage $fileStorage,
        private PhotoRepository $photoRepository,
        #[Autowire(service: 'doctrine.orm.application_entity_manager')]
        private EntityManagerInterface $entityManager,
        private MessageBusInterface $messageBus,
        private PhotoMetadataReader $metadataReader,
        private ImageManagerProvider $imageManagerProvider,
    ) {
    }

    /**
     * @param UploadedFile[] $files
     *
     * @return array{created: int, duplicates: int, failed: int}
     */
    public function upload(
        Album $album,
        array $files,
    ): array {
        $created = 0;
        $duplicates = 0;
        $failed = 0;
        $captureTimes = [];

        foreach ($files as $file) {
            $result = $this->storeOne(
                $album,
                $file,
            );

            match ($result['status']) {
                'created' => ++$created,
                'duplicate' => ++$duplicates,
                default => ++$failed,
            };

            if (null === $result['capturedAt']) {
                continue;
            }

            $captureTimes[] = $result['capturedAt'];
        }

        if ($created > 0) {
            $this->messageBus->dispatch(new GenerateAlbumCoverMessage(intval($album->id)));
            // Only genuine EXIF capture times may adjust the album's date range; a no-EXIF photo (scan, export) keeps
            // the upload time for ordering but must never extend a board-curated range to today.
            $this->widenDateRange(
                $album,
                $captureTimes,
            );
        }

        return [
            'created' => $created,
            'duplicates' => $duplicates,
            'failed' => $failed,
        ];
    }

    /**
     * Widen the album's date range to span the given EXIF capture times, extending each bound only outward. A board-set
     * range is never contracted, and an album whose upload had no EXIF dates keeps its existing range.
     *
     * @param DateTimeImmutable[] $captureTimes
     */
    private function widenDateRange(
        Album $album,
        array $captureTimes,
    ): void {
        if ([] === $captureTimes) {
            return;
        }

        $earliest = min($captureTimes);
        $latest = max($captureTimes);
        $changed = false;

        $start = $album->startDateTime;
        if (
            null === $start
            || $earliest < $start
        ) {
            $album->startDateTime = $earliest;
            $changed = true;
        }

        $end = $album->endDateTime;
        if (
            null === $end
            || $latest > $end
        ) {
            $album->endDateTime = $latest;
            $changed = true;
        }

        if (!$changed) {
            return;
        }

        $this->entityManager->flush();
    }

    /**
     * @return array{status: string, capturedAt: ?DateTimeImmutable} status is created|duplicate|failed; capturedAt is
     *                                                                the EXIF capture time, null when the photo has
     *                                                                none
     */
    private function storeOne(
        Album $album,
        UploadedFile $file,
    ): array {
        $stored = null;

        try {
            // Read the EXIF once: the uploader needs the orientation to size the photo, and the rest to fill its
            // columns once it is committed.
            $metadata = $this->metadataReader->read($file->getPathname());

            // The width/height source and the real-image check. Rejects anything neither reader can decode.
            $aspectRatio = $this->readAspectRatio(
                $file->getPathname(),
                $metadata->swapsAxes,
            );
            if (null === $aspectRatio) {
                return [
                    'status' => 'failed',
                    'capturedAt' => null,
                ];
            }

            // store() re-validates the MIME type and size limit and de-duplicates by content hash. Photos are scoped
            // per album, so the same bytes in another album get their own path and never share a file.
            $stored = $this->fileStorage->store(
                StorageNamespace::PhotoOriginal,
                $file->getPathname(),
                strval($album->id),
            );

            if (
                null !== $this->photoRepository->getPhotoByData(
                    $stored->path,
                    $album,
                )
            ) {
                return [
                    'status' => 'duplicate',
                    'capturedAt' => null,
                ];
            }

            $photo = new Photo();
            $photo->album = $album;
            $photo->path = $stored->path;
            // A non-EXIF photo still needs a (non-nullable) timestamp for ordering; the upload time is the fallback,
            // and applyTo() overrides it only when EXIF actually contained a capture time.
            $photo->dateTime = new DateTimeImmutable();
            $photo->aspectRatio = $aspectRatio;
            $metadata->applyTo($photo);

            $this->entityManager->persist($photo);
            $this->entityManager->flush();

            $this->messageBus->dispatch(new ProcessImageVariantsMessage($stored->path, ImageProfile::AlbumPhoto));

            return [
                'status' => 'created',
                'capturedAt' => $metadata->dateTime,
            ];
        } catch (Throwable) {
            // Reclaim the bytes freshly written this call; a pre-existing (deduplicated) file is left alone.
            if (
                null !== $stored
                && !$stored->deduplicated
            ) {
                $this->fileStorage->remove($stored->path);
            }

            return [
                'status' => 'failed',
                'capturedAt' => null,
            ];
        }
    }

    /**
     * The photo's aspect ratio (height / width). getimagesize is the cheap header read and doubles as the "is a real
     * image" check, but it cannot decode every accepted format (notably HEIC), so fall back to the image backend
     * (libvips), which can. Returns null when neither can read the file, i.e. it is not a usable image.
     */
    private function readAspectRatio(
        string $path,
        bool $swapsAxes,
    ): ?float {
        $dimensions = getimagesize($path);
        if (
            false !== $dimensions
            && $dimensions[0] > 0
            && $dimensions[1] > 0
        ) {
            // getimagesize reports the stored pixel dimensions and ignores the EXIF orientation tag, yet the served
            // variants (and the libvips fallback below) are EXIF-oriented, so a quarter-turn orientation swaps the
            // displayed axes. Swap them here too, or a rotated JPEG stores a landscape ratio for a portrait thumbnail.
            [
                $width, $height
            ] = $swapsAxes
                ? [
                    $dimensions[1],
                    $dimensions[0],
                ]
                : [
                    $dimensions[0],
                    $dimensions[1],
                ];

            return $height / $width;
        }

        try {
            $image = $this->imageManagerProvider->create()
                ->decodeBinary(strval(file_get_contents($path)))
                ->orient();

            return $image->width() > 0
                ? $image->height() / $image->width()
                : null;
        } catch (Throwable) {
            return null;
        }
    }
}
