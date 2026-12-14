<?php

declare(strict_types=1);

namespace App\Repository\Activity;

use App\Entity\Activity\ProposalLimit;
use App\Entity\Association\Body;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use SortDirection;

/**
 * @extends ServiceEntityRepository<ProposalLimit>
 */
class ProposalLimitRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct(
            $registry,
            ProposalLimit::class,
        );
    }

    public function findForBody(Body $body): ?ProposalLimit
    {
        return $this->findOneBy(['body' => $body]);
    }

    /**
     * The standing limits for a set of bodies at once, keyed by body, so listing every body a user may act for does
     * not cost one query per body.
     *
     * @param Body[] $bodies
     *
     * @return array<int, ProposalLimit>
     */
    public function findForBodies(array $bodies): array
    {
        if ([] === $bodies) {
            return [];
        }

        $limits = $this->createQueryBuilder('l')
            ->where('l.body IN (:bodies)')
            ->setParameter(
                'bodies',
                $bodies,
            )
            ->getQuery()
            ->getResult();

        $byBody = [];
        foreach ($limits as $limit) {
            $bodyId = $limit->body->id;

            if (null === $bodyId) {
                continue;
            }

            $byBody[$bodyId] = $limit;
        }

        return $byBody;
    }

    /**
     * Every standing exception the board has written down, for the screen that manages them. There is no row for a
     * body on the usual number, so this is a short list of exceptions rather than a roll call.
     *
     * @return ProposalLimit[]
     */
    public function findAllWithBody(): array
    {
        return $this->createQueryBuilder('l')
            ->select(
                'l',
                'o',
            )
            ->join(
                'l.body',
                'o',
            )
            ->orderBy(
                'o.abbr',
                SortDirection::Ascending,
            )
            ->getQuery()
            ->getResult();
    }
}
