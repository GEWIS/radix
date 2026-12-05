<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service\Decision;

use App\Entity\Decision\Enums\MeetingDocumentTag;
use App\Entity\Decision\Meeting;
use App\Entity\Decision\MeetingDocument;
use App\Entity\Decision\MeetingMinutes;
use App\Entity\Decision\MeetingPoint;
use App\Entity\User\User;
use App\Exception\Decision\DocumentTagConflict;
use App\Repository\Decision\MeetingDocumentRepository;
use App\Repository\Decision\MeetingRepository;
use App\Service\Application\FileStorage;
use App\Service\Decision\MeetingDocumentService;
use App\Tests\Integration\DatabaseTestCase;
use League\Flysystem\FilesystemOperator;

use function count;
use function substr;

/**
 * The lineage side of documents: tags on one meeting's appearance, carrying a document to another meeting, and what
 * removing one appearance does to the shared file and the thread.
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
            self::fail('A document open for discussion cannot be put up for decision.');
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
