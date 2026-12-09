<?php

declare(strict_types=1);

namespace App\Repository\Decision;

use App\Entity\Decision\MeetingDocumentComment;
use App\Entity\Decision\MeetingDocumentCommentReaction;
use App\Entity\Decision\Member;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<MeetingDocumentCommentReaction>
 */
class MeetingDocumentCommentReactionRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct(
            $registry,
            MeetingDocumentCommentReaction::class,
        );
    }

    public function findOneByCommentAndMember(
        MeetingDocumentComment $comment,
        Member $member,
    ): ?MeetingDocumentCommentReaction {
        return $this->findOneBy(
            [
                'comment' => $comment->id,
                'member' => $member->lidnr,
            ],
        );
    }

    /**
     * All reactions a member left, for the GDPR export.
     *
     * @return list<MeetingDocumentCommentReaction>
     */
    public function findByMember(Member $member): array
    {
        /** @var list<MeetingDocumentCommentReaction> $reactions */
        $reactions = $this->createQueryBuilder('r')
            ->where('r.member = :member')
            ->setParameter(
                'member',
                $member,
            )
            ->getQuery()
            ->getResult();

        return $reactions;
    }
}
