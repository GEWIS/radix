<?php

declare(strict_types=1);

namespace App\Repository\Association;

use App\Entity\Association\MeetingDocumentComment;
use App\Entity\Association\MeetingDocumentSeries;
use App\Entity\Association\Member;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use SortDirection;

use function intval;

/**
 * @extends ServiceEntityRepository<MeetingDocumentComment>
 */
class MeetingDocumentCommentRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct(
            $registry,
            MeetingDocumentComment::class,
        );
    }

    /**
     * Load the whole thread at once: comments with their author and meeting context, every reaction, and every
     * reply. Without this each comment rendered in the thread costs extra queries.
     */
    public function primeThread(MeetingDocumentSeries $series): void
    {
        // Rooted at the series: the fetch join fills the series' comments collection, so iterating
        // getComments() costs no query of its own.
        $this->getEntityManager()
            ->createQueryBuilder()
            ->select(
                's',
                'c',
                'a',
                'p',
                'pm',
                'r',
            )
            ->from(
                MeetingDocumentSeries::class,
                's',
            )
            ->leftJoin(
                's.comments',
                'c',
            )
            ->leftJoin(
                'c.author',
                'a',
            )
            ->leftJoin(
                'c.postedUnder',
                'p',
            )
            ->leftJoin(
                'p.meeting',
                'pm',
            )
            ->leftJoin(
                'c.reactions',
                'r',
            )
            ->where(
                's = :series',
            )
            ->setParameter(
                'series',
                $series,
            )
            ->getQuery()
            ->getResult();

        $this->createQueryBuilder('c')
            ->select(
                'c',
                'rep',
            )
            ->leftJoin(
                'c.replies',
                'rep',
            )
            ->where('c.series = :series')
            ->setParameter(
                'series',
                $series,
            )
            ->getQuery()
            ->getResult();
    }

    /**
     * @param list<int> $documentIds
     *
     * @return array<int, int>
     */
    public function countForDocumentIds(array $documentIds): array
    {
        if ([] === $documentIds) {
            return [];
        }

        $rows = $this->createQueryBuilder('c')
            ->select(
                'IDENTITY(c.postedUnder) AS document',
                'COUNT(c.id) AS comments',
            )
            ->where('c.postedUnder IN (:documents)')
            ->groupBy('c.postedUnder')
            ->setParameter(
                'documents',
                $documentIds,
            )
            ->getQuery()
            ->getResult();

        $counts = [];
        foreach ($rows as $row) {
            $counts[intval($row['document'])] = intval($row['comments']);
        }

        return $counts;
    }

    /**
     * @param list<int> $seriesIds
     *
     * @return array<int, int>
     */
    public function countForSeriesIds(array $seriesIds): array
    {
        if ([] === $seriesIds) {
            return [];
        }

        $rows = $this->createQueryBuilder('c')
            ->select(
                'IDENTITY(c.series) AS series',
                'COUNT(c.id) AS comments',
            )
            ->where('c.series IN (:series)')
            ->groupBy('c.series')
            ->setParameter(
                'series',
                $seriesIds,
            )
            ->getQuery()
            ->getResult();

        $counts = [];
        foreach ($rows as $row) {
            $counts[intval($row['series'])] = intval($row['comments']);
        }

        return $counts;
    }

    /**
     * All comments a member wrote, for the GDPR export.
     *
     * @return list<MeetingDocumentComment>
     */
    public function findByMember(Member $member): array
    {
        /** @var list<MeetingDocumentComment> $comments */
        $comments = $this->createQueryBuilder('c')
            ->where('c.author = :member')
            ->orderBy(
                'c.createdAt',
                SortDirection::Descending,
            )
            ->setParameter(
                'member',
                $member,
            )
            ->getQuery()
            ->getResult();

        return $comments;
    }
}
