<?php

declare(strict_types=1);

namespace App\Repository\Decision;

use App\Entity\Decision\Meeting;
use App\Entity\Decision\MeetingDocument;
use App\Entity\Decision\MeetingDocumentSeries;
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
     * All documents of a meeting with their versions, tags and series, in display order.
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
            'tag',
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
                'document.tagAssignments',
                'tag',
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

        return $documents;
    }

    public function findOneForMeetingAndSeries(
        Meeting $meeting,
        MeetingDocumentSeries $series,
    ): ?MeetingDocument {
        return $this->createQueryBuilder('document')
            ->join(
                'document.meeting',
                'm',
            )
            ->where('m.type = :type')
            ->andWhere('m.number = :number')
            ->andWhere('document.series = :series')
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
                $series,
            )
            ->getQuery()
            ->getOneOrNullResult();
    }
}
