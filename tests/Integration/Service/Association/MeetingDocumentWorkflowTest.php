<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service\Association;

use App\Entity\Association\Enums\MeetingDocumentTag;
use App\Entity\Association\Meeting;
use App\Entity\Association\MeetingDocument;
use App\Entity\Association\MeetingDocumentSeries;
use App\Entity\Association\MeetingMinutes;
use App\Entity\Association\MeetingPoint;
use App\Entity\Register\Enums\MeetingTypes;
use App\Entity\User\User;
use App\Exception\Association\DocumentTagConflict;
use App\Repository\Association\MeetingDocumentRepository;
use App\Repository\Association\MeetingRepository;
use App\Service\Application\FileStorage;
use App\Service\Association\MeetingDocumentService;
use App\Tests\Integration\DatabaseTestCase;
use League\Flysystem\FilesystemOperator;

use function count;
use function substr;

/**
 * The management side of documents across meetings: tags on one meeting's appearance, adding a document to another
 * meeting, and what removing one appearance does to the shared file and the thread.
 */
final class MeetingDocumentWorkflowTest extends DatabaseTestCase
{
    public function testTagsCanBeChangedButDiscussionAndDecisionCannotCoexist(): void
    {
        $document = $this->upcomingDocument('Agenda');
        $actor = $this->user(8000);

        self::assertTrue($document->hasTag(MeetingDocumentTag::Discussion));

        try {
            $this->service()->toggleTag(
                $document,
                MeetingDocumentTag::Decision,
                $actor,
            );
            self::fail('A document open for discussion cannot be marked for decision.');
        } catch (DocumentTagConflict) {
        }

        // Closing the discussion first makes the decision label possible.
        $this->service()->toggleTag(
            $document,
            MeetingDocumentTag::Discussion,
            $actor,
        );
        $this->service()->toggleTag(
            $document,
            MeetingDocumentTag::Decision,
            $actor,
        );

        self::assertTrue($document->hasTag(MeetingDocumentTag::Decision));
        self::assertFalse($document->hasTag(MeetingDocumentTag::Discussion));
    }

    public function testAddingFromAnEarlierMeetingCopiesTheLatestVersionAndKeepsTheSeries(): void
    {
        $source = $this->completeDocument('Financial report');
        $target = $this->upcomingMeeting();
        $point = $target->getPoints()->first();
        self::assertInstanceOf(
            MeetingPoint::class,
            $point,
        );

        $added = $this->service()->addFromEarlierMeeting(
            $source,
            $target,
            $point,
            $this->user(8000),
        );

        self::assertSame(
            $source->series,
            $added->series,
        );
        self::assertSame(
            $source,
            $added->sourceDocument,
        );
        self::assertSame(
            $source->name,
            $added->name,
        );
        self::assertSame(
            $point,
            $added->point,
        );
        self::assertSame(
            $source->getLatestVersion()?->path,
            $added->getLatestVersion()?->path,
        );
        self::assertSame(
            [],
            $added->getTags(),
        );
    }

    public function testRemovingOneAppearanceKeepsTheSharedFile(): void
    {
        $source = $this->completeDocument('Financial report');
        $target = $this->upcomingMeeting();
        $path = $source->getLatestVersion()?->path;
        self::assertNotNull($path);

        $storage = self::getContainer()->get('default.storage');
        self::assertInstanceOf(
            FilesystemOperator::class,
            $storage,
        );
        if (!$storage->fileExists($path)) {
            $storage->write(
                $path,
                '%PDF-1.4',
            );
        }

        $this->service()->addFromEarlierMeeting(
            $source,
            $target,
            null,
            $this->user(8000),
        );
        $this->service()->deleteDocument(
            $source,
            $this->user(8000),
        );

        self::assertSame(
            'PDF',
            substr(
                self::getContainer()->get(FileStorage::class)->read($path),
                1,
                3,
            ),
        );
    }

    public function testRemovingAnAppearanceWithoutCommentsHardDeletesItAndKeepsTheSharedFile(): void
    {
        $source = $this->completeDocument('Letter to the GMM');
        $target = $this->upcomingMeeting();
        $path = $source->getLatestVersion()?->path;
        self::assertNotNull($path);

        $storage = self::getContainer()->get('default.storage');
        self::assertInstanceOf(
            FilesystemOperator::class,
            $storage,
        );
        if (!$storage->fileExists($path)) {
            $storage->write(
                $path,
                '%PDF-1.4',
            );
        }

        $this->service()->addFromEarlierMeeting(
            $source,
            $target,
            null,
            $this->user(8000),
        );
        $sourceId = (int) $source->id;

        $this->service()->deleteDocument(
            $source,
            $this->user(8000),
        );

        // No comment was posted under the source, so it is hard-deleted rather than marked removed.
        $this->entityManager->clear();
        self::assertNull(
            self::getContainer()->get(MeetingDocumentRepository::class)->find($sourceId),
        );

        // The copy shares the stored file, so the file itself is kept.
        self::assertSame(
            'PDF',
            substr(
                self::getContainer()->get(FileStorage::class)->read($path),
                1,
                3,
            ),
        );
    }

    public function testRemovingACopyOfADocumentedSeriesHardDeletesTheCopyAndKeepsTheThread(): void
    {
        $source = $this->completeDocument('Budget');
        $seriesId = (int) $source->series->id;
        $comments = count($source->series->getComments());
        self::assertGreaterThan(
            0,
            $comments,
        );

        // The budget series has two appearances in the seed; the copy lands in the processing GMM, where the
        // series has no appearance and nothing is posted under it before it is removed again.
        $copy = $this->service()->addFromEarlierMeeting(
            $source,
            $this->processingMeeting(),
            null,
            $this->user(8000),
        );
        $copyId = (int) $copy->id;

        $this->service()->deleteDocument(
            $copy,
            $this->user(8000),
        );

        // No comment was posted under the copy, so it is hard-deleted even though the series has a discussion at
        // another appearance.
        $this->entityManager->clear();
        self::assertNull(
            self::getContainer()->get(MeetingDocumentRepository::class)->find($copyId),
        );

        $series = $this->entityManager->find(
            MeetingDocumentSeries::class,
            $seriesId,
        );
        self::assertNotNull($series);
        self::assertCount(
            $comments,
            $series->getComments(),
        );
    }

    public function testRemovingTheLastAppearanceWithADiscussionKeepsTheThread(): void
    {
        $document = $this->completeDocument('Budget');
        $comments = count($document->series->getComments());
        self::assertGreaterThan(
            0,
            $comments,
        );

        $this->service()->deleteDocument(
            $document,
            $this->user(8000),
        );

        self::assertTrue($document->isRemoved());
        self::assertCount(
            $comments,
            $document->series->getComments(),
        );

        $this->service()->restoreDocument(
            $document,
            $this->user(8000),
        );
        self::assertFalse($document->isRemoved());
    }

    private function service(): MeetingDocumentService
    {
        return self::getContainer()->get(MeetingDocumentService::class);
    }

    private function upcomingMeeting(): Meeting
    {
        $meeting = self::getContainer()->get(MeetingRepository::class)->findUpcomingALVs()[0];
        self::assertInstanceOf(
            Meeting::class,
            $meeting,
        );

        return $meeting;
    }

    private function upcomingDocument(string $name): MeetingDocument
    {
        return $this->documentNamed(
            $this->upcomingMeeting(),
            $name,
        );
    }

    private function completeDocument(string $name): MeetingDocument
    {
        $minutes = $this->entityManager->getRepository(MeetingMinutes::class)->findAll()[0];
        self::assertInstanceOf(
            MeetingMinutes::class,
            $minutes,
        );

        return $this->documentNamed(
            $minutes->meeting,
            $name,
        );
    }

    private function completeGmmNumber(): int
    {
        $minutes = $this->entityManager->getRepository(MeetingMinutes::class)->findAll();
        self::assertCount(
            1,
            $minutes,
        );

        return $minutes[0]->meeting->number;
    }

    private function processingMeeting(): Meeting
    {
        $meeting = $this->entityManager->find(
            Meeting::class,
            [
                'type' => MeetingTypes::ALV,
                'number' => $this->completeGmmNumber() + 1,
            ],
        );
        self::assertNotNull($meeting);

        return $meeting;
    }

    private function documentNamed(
        Meeting $meeting,
        string $name,
    ): MeetingDocument {
        foreach (self::getContainer()->get(MeetingDocumentRepository::class)->findForMeeting($meeting) as $document) {
            if ($document->name === $name) {
                return $document;
            }
        }

        self::fail('The seed does not contain the document ' . $name . '.');
    }

    private function user(int $lidnr): User
    {
        $user = $this->entityManager->getRepository(User::class)->find($lidnr);
        self::assertInstanceOf(
            User::class,
            $user,
        );

        return $user;
    }
}
