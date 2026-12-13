<?php

declare(strict_types=1);

namespace App\Repository\Association;

use App\Entity\Association\Meeting;
use App\Entity\Association\MeetingDocument;
use App\Entity\Association\MeetingDocumentVersion;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use SortDirection;

/**
 * @extends ServiceEntityRepository<MeetingDocument>
 */
class MeetingDocumentRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct(
            $registry,
            MeetingDocument::class,
        );
    }

    /**
     * All documents of a meeting with their versions, series and source appearance, in display order. The tags are
     * fetched in a second query and attached to the documents: joining both collections would multiply every row by
     * versions times tags.
     *
     * @return list<MeetingDocument>
     */
    public function findForMeeting(
        Meeting $meeting,
        bool $includeRemoved = false,
    ): array {
        $qb = $this->createQueryBuilder('document');
        $qb->select(
            'document',
            'version',
            'series',
            'source',
            'sourceMeeting',
        )
            ->leftJoin(
                'document.versions',
                'version',
            )
            ->join(
                'document.series',
                'series',
            )
            ->leftJoin(
                'document.sourceDocument',
                'source',
            )
            ->leftJoin(
                'source.meeting',
                'sourceMeeting',
            )
            ->join(
                'document.meeting',
                'm',
            )
            ->where('m.type = :type')
            ->andWhere('m.number = :number')
            ->orderBy(
                'document.displayPosition',
                SortDirection::Ascending,
            )
            ->addOrderBy(
                'document.id',
                SortDirection::Ascending,
            );

        if (!$includeRemoved) {
            $qb->andWhere('document.removedAt IS NULL');
        }

        $qb->setParameter(
            ':type',
            $meeting->type,
        );
        $qb->setParameter(
            ':number',
            $meeting->number,
        );

        /** @var list<MeetingDocument> $documents */
        $documents = $qb->getQuery()->getResult();

        $this->attachTags($documents);

        return $documents;
    }

    /**
     * Which of these series already have an appearance at this meeting, keyed by series id. The duplicate check for
     * adding documents from an earlier meeting runs once for the whole batch.
     *
     * @param list<int> $seriesIds
     *
     * @return array<int, MeetingDocument>
     */
    public function findForMeetingAndSeriesIds(
        Meeting $meeting,
        array $seriesIds,
    ): array {
        if ([] === $seriesIds) {
            return [];
        }

        $documents = $this->createQueryBuilder('document')
            ->join(
                'document.meeting',
                'm',
            )
            ->where('m.type = :type')
            ->andWhere('m.number = :number')
            ->andWhere('document.series IN (:series)')
            ->setParameter(
                'type',
                $meeting->type,
            )
            ->setParameter(
                'number',
                $meeting->number,
            )
            ->setParameter(
                'series',
                $seriesIds,
            )
            ->getQuery()
            ->getResult();

        $existing = [];
        foreach ($documents as $document) {
            $existing[(int) $document->series->id] = $document;
        }

        return $existing;
    }

    /**
     * The latest version of each of these documents, keyed by document id. The latest is the version with the
     * highest id, the one {@see MeetingDocument::getLatestVersion()} returns.
     *
     * @param list<int> $documentIds
     *
     * @return array<int, MeetingDocumentVersion>
     */
    public function findLatestVersionsForDocuments(array $documentIds): array
    {
        if ([] === $documentIds) {
            return [];
        }

        $rows = $this->getEntityManager()
            ->createQueryBuilder()
            ->select(
                'MAX(version.id) AS latestId',
            )
            ->from(
                MeetingDocumentVersion::class,
                'version',
            )
            ->where(
                'version.document IN (:documents)',
            )
            ->groupBy(
                'version.document',
            )
            ->setParameter(
                'documents',
                $documentIds,
            )
            ->getQuery()
            ->getResult();

        $latestIds = [];
        foreach ($rows as $row) {
            $latestIds[] = (int) $row['latestId'];
        }

        if ([] === $latestIds) {
            return [];
        }

        $versions = $this->getEntityManager()
            ->getRepository(MeetingDocumentVersion::class)
            ->findBy(
                [
                    'id' => $latestIds,
                ],
            );

        $latest = [];
        foreach ($versions as $version) {
            $latest[(int) $version->document->id] = $version;
        }

        return $latest;
    }

    /**
     * @param list<MeetingDocument> $documents
     */
    private function attachTags(array $documents): void
    {
        if ([] === $documents) {
            return;
        }

        $ids = [];
        foreach ($documents as $document) {
            $ids[] = (int) $document->id;
        }

        // Fetch-joining the collection in a second query: joining it to the document query would multiply every
        // row by versions times tags, and initializing each document's lazy collection through the entity would
        // cost a SELECT per document. The LEFT JOIN also initialises the collection of untagged documents.
        $this->getEntityManager()
            ->createQueryBuilder()
            ->select(
                'document',
                'assignment',
            )
            ->from(
                MeetingDocument::class,
                'document',
            )
            ->leftJoin(
                'document.tagAssignments',
                'assignment',
            )
            ->where(
                'document IN (:documents)',
            )
            ->orderBy(
                'assignment.tag',
                SortDirection::Ascending,
            )
            ->setParameter(
                'documents',
                $ids,
            )
            ->getQuery()
            ->getResult();
    }
}
