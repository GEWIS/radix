<?php

declare(strict_types=1);

namespace App\Repository\Frontpage;

use App\Entity\Association\Member;
use App\Entity\Frontpage\Poll;
use App\Entity\Frontpage\PollVote;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use SortDirection;

use function intval;

/**
 * @extends ServiceEntityRepository<PollVote>
 */
class PollVoteRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct(
            $registry,
            PollVote::class,
        );
    }

    /**
     * Find the vote of a certain user on a poll.
     */
    public function findVote(
        int $pollId,
        ?int $lidnr,
    ): ?PollVote {
        return $this->findOneBy(
            [
                'poll' => $pollId,
                'respondent' => $lidnr,
            ],
        );
    }

    /**
     * @param list<Poll> $polls
     *
     * @return array<int, true>
     */
    public function answeredOf(
        array $polls,
        Member $member,
    ): array {
        if ([] === $polls) {
            return [];
        }

        $answered = [];

        $rows = $this->createQueryBuilder('v')
            ->select('IDENTITY(v.poll) AS pollId')
            ->where('v.poll IN (:polls)')
            ->andWhere('v.respondent = :member')
            ->setParameter(
                'polls',
                $polls,
            )
            ->setParameter(
                'member',
                $member->lidnr,
            )
            ->getQuery()
            ->getScalarResult();

        foreach ($rows as $row) {
            $answered[intval($row['pollId'])] = true;
        }

        return $answered;
    }

    /**
     * How many votes each answer of a poll has, keyed by answer id, counted in one query. Answers no member picked are
     * absent. This is what the tallies are built from before the votes themselves are deleted.
     *
     * @return array<int, int>
     */
    public function countsForPoll(Poll $poll): array
    {
        $counts = [];

        $rows = $this->createQueryBuilder('v')
            ->select(
                'IDENTITY(v.pollOption) AS optionId',
                'COUNT(v.respondent) AS total',
            )
            ->where('v.poll = :poll')
            ->setParameter(
                'poll',
                $poll->id,
            )
            ->groupBy('v.pollOption')
            ->getQuery()
            ->getScalarResult();

        foreach ($rows as $row) {
            $counts[intval($row['optionId'])] = intval($row['total']);
        }

        return $counts;
    }

    /**
     * Deletes every vote on a poll in a single statement, once the answers have been counted into the tallies. The
     * votes are gone from the database rather than from the entity manager, so anything that has one loaded is
     * out of date afterwards.
     */
    public function deleteForPoll(Poll $poll): int
    {
        return intval($this->createQueryBuilder('v')
            ->delete()
            ->where('v.poll = :poll')
            ->setParameter(
                'poll',
                $poll->id,
            )
            ->getQuery()
            ->execute());
    }

    /**
     * Get all poll votes cast by a specific member.
     *
     * @return PollVote[]
     */
    public function findVotesByMember(Member $member): array
    {
        $qb = $this->createQueryBuilder('v');
        $qb->where('v.respondent = :member')
            ->orderBy(
                'v.poll',
                SortDirection::Descending,
            )
            ->setParameter(
                'member',
                $member->lidnr,
            );

        return $qb->getQuery()->getResult();
    }
}
