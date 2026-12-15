<?php

declare(strict_types=1);

namespace App\Service\Association;

use App\Entity\Application\Enums\StorageNamespace;
use App\Entity\Association\Enums\MeetingActivityVerbs;
use App\Entity\Association\Enums\MeetingDocumentTag;
use App\Entity\Association\Meeting;
use App\Entity\Association\MeetingDocument;
use App\Entity\Association\MeetingDocumentComment;
use App\Entity\Association\MeetingDocumentSeries;
use App\Entity\Association\MeetingDocumentVersion;
use App\Entity\Association\MeetingPoint;
use App\Entity\User\User;
use App\Exception\Association\DocumentTagConflict;
use App\Exception\Association\DocumentTagsLocked;
use App\Repository\Association\MeetingDocumentRepository;
use App\Repository\Association\MeetingPointRepository;
use App\Service\Application\FileStorage;
use DateTimeImmutable;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\File\UploadedFile;

use function array_flip;
use function array_keys;
use function array_map;
use function array_values;
use function count;
use function implode;
use function max;
use function sprintf;

/**
 * The write side of meeting agenda management: agenda points, documents, and their versions. Every mutation is
 * recorded in the activity feed and flushed immediately, so the management page's inline edits persist one by one.
 *
 * Editing stays allowed after the meeting has taken place: renumbering points afterwards is how the board corrects a
 * shifted agenda so the register's decisions match up again. Tags are the exception: they record what members were
 * asked to do, so they cannot change once the meeting has taken place.
 */
final readonly class MeetingDocumentService
{
    public function __construct(
        #[Autowire(service: 'doctrine.orm.application_entity_manager')]
        private EntityManagerInterface $entityManager,
        private FileStorage $fileStorage,
        private MeetingActivityLogger $activityLogger,
        private MeetingDocumentRepository $meetingDocumentRepository,
        private MeetingPointRepository $meetingPointRepository,
    ) {
    }

    public function createPoint(
        Meeting $meeting,
        string $number,
        string $title,
        User $actor,
    ): MeetingPoint {
        $point = new MeetingPoint();
        $point->setMeeting($meeting);
        $point->number = $number;
        $point->title = $title;
        $point->displayPosition = count($meeting->getPoints());

        $this->entityManager->persist($point);
        $this->activityLogger->log(
            $actor,
            $meeting,
            MeetingActivityVerbs::PointCreated,
            sprintf(
                '%s %s',
                $number,
                $title,
            ),
        );
        $this->entityManager->flush();

        return $point;
    }

    public function updatePoint(
        MeetingPoint $point,
        string $number,
        string $title,
        User $actor,
    ): void {
        if (
            $point->number === $number
            && $point->title === $title
        ) {
            return;
        }

        $point->number = $number;
        $point->title = $title;

        $this->activityLogger->log(
            $actor,
            $point->meeting,
            MeetingActivityVerbs::PointUpdated,
            sprintf(
                '%s %s',
                $number,
                $title,
            ),
        );
        $this->entityManager->flush();
    }

    /**
     * Removing an agenda point moves its documents to the end of the meeting-level group; files are never lost.
     */
    public function deletePoint(
        MeetingPoint $point,
        User $actor,
    ): void {
        $meeting = $point->meeting;

        $position = 0;
        foreach ($meeting->getDocuments() as $document) {
            if (null !== $document->point) {
                continue;
            }

            $position++;
        }

        foreach ($point->getDocuments() as $document) {
            $document->point = null;
            $document->displayPosition = $position;
            $position++;
        }

        $this->entityManager->remove($point);
        $this->activityLogger->log(
            $actor,
            $meeting,
            MeetingActivityVerbs::PointDeleted,
            sprintf(
                '%s %s',
                $point->number,
                $point->title,
            ),
        );
        $this->entityManager->flush();
    }

    /**
     * @param list<int> $orderedIds
     */
    public function reorderPoints(
        Meeting $meeting,
        array $orderedIds,
        User $actor,
    ): void {
        $positions = array_flip($orderedIds);

        foreach ($meeting->getPoints() as $point) {
            $position = $positions[(int) $point->id] ?? null;

            if (null === $position) {
                continue;
            }

            $point->displayPosition = $position;
        }

        $this->activityLogger->log(
            $actor,
            $meeting,
            MeetingActivityVerbs::PointsReordered,
            '',
        );
        $this->entityManager->flush();
    }

    public function uploadDocument(
        Meeting $meeting,
        ?MeetingPoint $point,
        string $name,
        UploadedFile $file,
        string $versionLabel,
        User $actor,
    ): MeetingDocument {
        $series = new MeetingDocumentSeries();
        $this->entityManager->persist($series);

        $document = new MeetingDocument();
        $document->setSeries($series);
        $document->setMeeting($meeting);
        $document->point = $point;
        $document->name = $name;
        $document->displayPosition = null === $point
            ? $this->nextMeetingLevelPosition($meeting)
            : $this->nextPointPosition($point);

        $this->entityManager->persist($document);
        $this->entityManager->persist($this->createVersion(
            $document,
            $file,
            $versionLabel,
            $actor,
        ));

        $this->activityLogger->log(
            $actor,
            $meeting,
            MeetingActivityVerbs::DocumentUploaded,
            sprintf(
                '%s (%s)',
                $name,
                $versionLabel,
            ),
        );
        $this->entityManager->flush();

        return $document;
    }

    public function uploadVersion(
        MeetingDocument $document,
        UploadedFile $file,
        string $versionLabel,
        User $actor,
    ): MeetingDocumentVersion {
        $version = $this->createVersion(
            $document,
            $file,
            $versionLabel,
            $actor,
        );

        $this->entityManager->persist($version);
        $this->activityLogger->log(
            $actor,
            $document->meeting,
            MeetingActivityVerbs::DocumentVersionUploaded,
            sprintf(
                '%s (%s)',
                $document->name,
                $versionLabel,
            ),
        );
        $this->entityManager->flush();

        return $version;
    }

    public function renameDocument(
        MeetingDocument $document,
        string $name,
        User $actor,
    ): void {
        if ($document->name === $name) {
            return;
        }

        $document->name = $name;
        $this->activityLogger->log(
            $actor,
            $document->meeting,
            MeetingActivityVerbs::DocumentRenamed,
            $name,
        );
        $this->entityManager->flush();
    }

    /**
     * Removes the document with all its versions, unlinking their stored files once the rows are gone.
     *
     * When the appearance has a discussion of its own, it is only marked removed: the thread and its original
     * text must survive, so the member page hides the document and the board can restore it. An appearance
     * without comments of its own is hard-deleted, even when the series has a discussion at another appearance.
     */
    public function deleteDocument(
        MeetingDocument $document,
        User $actor,
    ): void {
        $ownComments = $this->entityManager
            ->getRepository(MeetingDocumentComment::class)
            ->countForDocumentIds([(int) $document->id])[(int) $document->id] ?? 0;

        if (0 < $ownComments) {
            $document->remove($actor);
            $this->activityLogger->log(
                $actor,
                $document->meeting,
                MeetingActivityVerbs::DocumentDeleted,
                $document->name,
            );
            $this->entityManager->flush();

            return;
        }

        $series = $document->series;
        $lastInSeries = 1 === $series->getDocuments()->count();
        $paths = [];
        foreach ($document->getVersions() as $version) {
            $paths[] = $version->path;
            $this->entityManager->remove($version);
        }

        $this->entityManager->remove($document);
        $this->activityLogger->log(
            $actor,
            $document->meeting,
            MeetingActivityVerbs::DocumentDeleted,
            $document->name,
        );
        $this->entityManager->flush();

        if ($lastInSeries) {
            $this->entityManager->remove($series);
            $this->entityManager->flush();
        }

        $remaining = [];
        if ([] !== $paths) {
            $rows = $this->entityManager
                ->createQueryBuilder()
                ->select(
                    'version.path AS path',
                    'COUNT(version.id) AS remaining',
                )
                ->from(
                    MeetingDocumentVersion::class,
                    'version',
                )
                ->where(
                    'version.path IN (:paths)',
                )
                ->groupBy(
                    'version.path',
                )
                ->setParameter(
                    'paths',
                    $paths,
                )
                ->getQuery()
                ->getResult();

            foreach ($rows as $row) {
                $remaining[$row['path']] = (int) $row['remaining'];
            }
        }

        foreach ($paths as $path) {
            // A version added at a later meeting shares the stored file with the appearance it came from, so the
            // file is removed only once no row points at it any more.
            if (0 !== ($remaining[$path] ?? 0)) {
                continue;
            }

            $this->fileStorage->remove($path);
        }
    }

    /**
     * Adds the selected documents to $meeting, each from an earlier meeting of the same type. A source is skipped
     * when it is not from a strictly earlier meeting, has been removed, or belongs to a series already in the
     * meeting; an agenda point is used only when it belongs to $meeting. The first concurrent insert of a series
     * stops the run; what was added before it is kept, so the unit of work never contains a failed insert.
     *
     * @param array<mixed>         $documentIds the submitted document identifiers, in submission order
     * @param array<string, mixed> $points      the submitted agenda point, keyed by document identifier
     *
     * @return int the number of documents added
     */
    public function addSelectedFromEarlierMeeting(
        Meeting $meeting,
        array $documentIds,
        array $points,
        User $actor,
    ): int {
        $wantedIds = [];
        foreach ($documentIds as $id) {
            $wantedIds[] = (int) $id;
        }

        $eligible = [];
        if ([] !== $wantedIds) {
            foreach ($this->meetingDocumentRepository->findBy(['id' => $wantedIds]) as $source) {
                if (
                    $source->meeting->type !== $meeting->type
                    || $source->meeting->number >= $meeting->number
                    || $source->isRemoved()
                ) {
                    continue;
                }

                $eligible[(int) $source->id] = $source;
            }
        }

        $existingBySeries = $this->meetingDocumentRepository->findForMeetingAndSeriesIds(
            $meeting,
            array_values(
                array_map(
                    static fn (MeetingDocument $source): int => (int) $source->series->id,
                    $eligible,
                ),
            ),
        );

        $pointIds = [];
        foreach ($eligible as $id => $source) {
            $pointId = (int) ($points[(string) $id] ?? 0);
            if ($pointId <= 0) {
                continue;
            }

            $pointIds[] = $pointId;
        }

        $pointsById = [];
        if ([] !== $pointIds) {
            foreach ($this->meetingPointRepository->findBy(['id' => $pointIds]) as $point) {
                if ($point->meeting !== $meeting) {
                    continue;
                }

                $pointsById[(int) $point->id] = $point;
            }
        }

        $latestVersions = $this->meetingDocumentRepository->findLatestVersionsForDocuments(
            array_keys($eligible),
        );

        $added = 0;
        foreach ($documentIds as $id) {
            $source = $eligible[(int) $id] ?? null;

            if (
                null === $source
                || isset($existingBySeries[(int) $source->series->id])
            ) {
                continue;
            }

            try {
                $this->addFromEarlierMeeting(
                    $source,
                    $meeting,
                    $pointsById[(int) ($points[(string) $id] ?? 0)] ?? null,
                    $actor,
                    $latestVersions[(int) $source->id] ?? null,
                );
                $added++;
            } catch (UniqueConstraintViolationException) {
                // Another request added this series between the check above and the insert. The failed insert
                // stays in the unit of work, so later flushes would fail on it too: stop and keep what was added.
                break;
            }
        }

        return $added;
    }

    /**
     * Add an existing document to another meeting. The versions are copied row by row, sharing the stored file, so
     * the earlier meeting keeps its own version; tags are deliberately not copied, because what the document is for
     * at the new meeting is a new decision for the board.
     *
     * `$latestVersion` is the version row to copy; when null the source's latest version is loaded. Passing
     * pre-fetched versions saves the lazy load per document when several are added at once.
     */
    public function addFromEarlierMeeting(
        MeetingDocument $source,
        Meeting $meeting,
        ?MeetingPoint $point,
        User $actor,
        ?MeetingDocumentVersion $latestVersion = null,
    ): MeetingDocument {
        $document = new MeetingDocument();
        $document->setSeries($source->series);
        $document->setMeeting($meeting);
        $document->setSourceDocument($source);
        $document->point = $point;
        $document->name = $source->name;
        $document->displayPosition = null === $point
            ? $this->nextMeetingLevelPosition($meeting)
            : $this->nextPointPosition($point);

        $this->entityManager->persist($document);

        $latest = $latestVersion ?? $source->getLatestVersion();
        if (null !== $latest) {
            $version = new MeetingDocumentVersion();
            $version->setDocument($document);
            $version->versionLabel = $latest->versionLabel;
            $version->path = $latest->path;
            $version->uploadedBy = $latest->uploadedBy;
            $version->uploadedAt = $latest->uploadedAt;
            $this->entityManager->persist($version);
        }

        $this->activityLogger->log(
            $actor,
            $meeting,
            MeetingActivityVerbs::DocumentAddedFromEarlierMeeting,
            sprintf(
                '%s (from %s %d)',
                $source->name,
                $source->meeting->type->value,
                $source->meeting->number,
            ),
        );
        $this->entityManager->flush();

        return $document;
    }

    public function restoreDocument(
        MeetingDocument $document,
        User $actor,
    ): void {
        if (!$document->isRemoved()) {
            return;
        }

        $document->restore();
        $this->activityLogger->log(
            $actor,
            $document->meeting,
            MeetingActivityVerbs::DocumentRestored,
            $document->name,
        );
        $this->entityManager->flush();
    }

    public function toggleTag(
        MeetingDocument $document,
        MeetingDocumentTag $tag,
        User $actor,
    ): void {
        if ($document->meeting->date < new DateTimeImmutable('today')) {
            throw new DocumentTagsLocked();
        }

        if ($document->hasTag($tag)) {
            $document->removeTag($tag);

            if (MeetingDocumentTag::Discussion === $tag) {
                // A leftover deadline would silently reopen the old window when the tag is added again.
                $document->discussionClosesAt = null;
            }
        } else {
            if (
                (
                    MeetingDocumentTag::Decision === $tag
                    && $document->hasTag(MeetingDocumentTag::Discussion)
                )
                || (
                    MeetingDocumentTag::Discussion === $tag
                    && $document->hasTag(MeetingDocumentTag::Decision)
                )
            ) {
                throw new DocumentTagConflict();
            }

            $document->addTag($tag);
        }

        $this->activityLogger->log(
            $actor,
            $document->meeting,
            MeetingActivityVerbs::DocumentTagsUpdated,
            sprintf(
                '%s (%s)',
                $document->name,
                implode(
                    ', ',
                    array_map(
                        static fn (MeetingDocumentTag $tag): string => $tag->value,
                        $document->getTags(),
                    ),
                ),
            ),
        );
        $this->entityManager->flush();
    }

    public function setDiscussionClosesAt(
        MeetingDocument $document,
        ?DateTimeImmutable $closesAt,
        User $actor,
    ): void {
        if (
            (null === $closesAt && null === $document->discussionClosesAt)
            || (
                null !== $closesAt
                && $document->discussionClosesAt?->getTimestamp() === $closesAt->getTimestamp()
            )
        ) {
            return;
        }

        $document->discussionClosesAt = $closesAt;
        $this->activityLogger->log(
            $actor,
            $document->meeting,
            MeetingActivityVerbs::DiscussionDeadlineUpdated,
            $document->name,
        );
        $this->entityManager->flush();
    }

    /**
     * Reorders the documents within one agenda point or, when `$point` is null, within the meeting-level group.
     *
     * @param list<int> $orderedIds
     */
    public function reorderDocuments(
        Meeting $meeting,
        ?MeetingPoint $point,
        array $orderedIds,
        User $actor,
    ): void {
        $positions = array_flip($orderedIds);
        $documents = null === $point
            ? $meeting->getDocuments()
            : $point->getDocuments();

        foreach ($documents as $document) {
            if (
                null === $point
                && null !== $document->point
            ) {
                continue;
            }

            $position = $positions[(int) $document->id] ?? null;

            if (null === $position) {
                continue;
            }

            $document->displayPosition = $position;
        }

        $this->activityLogger->log(
            $actor,
            $meeting,
            MeetingActivityVerbs::DocumentsReordered,
            '',
        );
        $this->entityManager->flush();
    }

    private function createVersion(
        MeetingDocument $document,
        UploadedFile $file,
        string $versionLabel,
        User $actor,
    ): MeetingDocumentVersion {
        $version = new MeetingDocumentVersion();
        $version->setDocument($document);
        $version->versionLabel = $versionLabel;
        $version->path = $this->fileStorage->store(
            StorageNamespace::MeetingDocument,
            $file->getPathname(),
            $document->meeting->getStorageScope(),
        )->path;
        $version->uploadedBy = $actor;
        $version->uploadedAt = new DateTimeImmutable();

        return $version;
    }

    private function nextMeetingLevelPosition(Meeting $meeting): int
    {
        $positions = [];
        foreach ($meeting->getDocuments() as $document) {
            if (null !== $document->point) {
                continue;
            }

            $positions[] = $document->displayPosition;
        }

        return $this->nextPosition($positions);
    }

    private function nextPointPosition(MeetingPoint $point): int
    {
        $positions = [];
        foreach ($point->getDocuments() as $document) {
            $positions[] = $document->displayPosition;
        }

        return $this->nextPosition($positions);
    }

    /**
     * @param list<int> $positions
     */
    private function nextPosition(array $positions): int
    {
        return [] === $positions
            ? 0
            : max($positions) + 1;
    }
}
