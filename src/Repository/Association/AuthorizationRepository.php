<?php

declare(strict_types=1);

namespace App\Repository\Association;

use App\Entity\Association\Authorization;
use App\Entity\Association\Member;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

use function mb_strtolower;
use function sprintf;
use function trim;

/**
 * @extends ServiceEntityRepository<Authorization>
 */
class AuthorizationRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct(
            $registry,
            Authorization::class,
        );
    }

    /**
     * One page of a meeting's authorizations, ordered by id so paging is stable; an empty search means every
     * authorization of that meeting. The live overview clamps a page past the end to the last existing page.
     *
     * @return array{items: list<Authorization>, total: int}
     */
    public function findPageByType(
        int $meetingNumber,
        bool $revoked,
        string $search,
        int $page,
        int $pageSize,
    ): array {
        $total = $this->countByType(
            $meetingNumber,
            $revoked,
            $search,
        );

        /** @var list<Authorization> $items */
        $items = $this->pageByType(
            $meetingNumber,
            $revoked,
            $search,
        )
            ->orderBy(
                'a.id',
                'ASC',
            )
            ->setFirstResult(($page - 1) * $pageSize)
            ->setMaxResults($pageSize)
            ->getQuery()
            ->getResult();

        return [
            'items' => $items,
            'total' => $total,
        ];
    }

    public function countByType(
        int $meetingNumber,
        bool $revoked,
        string $search,
    ): int {
        return (int) $this->pageByType(
            $meetingNumber,
            $revoked,
            $search,
        )
            ->select('COUNT(a.id)')
            ->getQuery()
            ->getSingleScalarResult();
    }

    private function pageByType(
        int $meetingNumber,
        bool $revoked,
        string $search,
    ): QueryBuilder {
        $qb = $this->createQueryBuilder('a');
        $qb->where('a.meetingNumber = :meetingNumber')
            ->setParameter(
                'meetingNumber',
                $meetingNumber,
            );

        if ($revoked) {
            $qb->andWhere('a.revokedAt IS NOT NULL');
        } else {
            $qb->andWhere('a.revokedAt IS NULL');
        }

        $search = trim($search);
        if ('' !== $search) {
            // The needle folds through the same LOWER(UNACCENT(...)) as the names, so a search without accents
            // finds a name with them, as the member searches do.
            $fullName = static fn (string $alias): string => sprintf(
                "LOWER(UNACCENT(CONCAT(%s.firstName, ' ', %s.middleName, ' ', %s.lastName)))",
                $alias,
                $alias,
                $alias,
            );

            $qb->leftJoin(
                'a.authorizer',
                'aw',
            )
                ->leftJoin(
                    'a.recipient',
                    'rw',
                )
                ->andWhere(
                    $qb->expr()->orX(
                        $qb->expr()->like(
                            $fullName('aw'),
                            'LOWER(UNACCENT(:needle))',
                        ),
                        $qb->expr()->like(
                            $fullName('rw'),
                            'LOWER(UNACCENT(:needle))',
                        ),
                    ),
                )
                ->setParameter(
                    'needle',
                    '%' . mb_strtolower($search) . '%',
                );
        }

        return $qb;
    }

    /**
     * Find non-revoked authorizations for a meeting for a user.
     */
    public function findUserAuthorization(
        int $meetingNumber,
        Member $authorizer,
    ): ?Authorization {
        $qb = $this->createQueryBuilder('a');
        $qb->where('a.meetingNumber = :meetingNumber')
            ->andWhere('a.authorizer = :authorizer')
            ->andWhere('a.revokedAt IS NULL')
            ->setParameter(
                'meetingNumber',
                $meetingNumber,
            )
            ->setParameter(
                'authorizer',
                $authorizer->lidnr,
            );

        return $qb->getQuery()->getOneOrNullResult();
    }

    /**
     * Find non-revoked authorizations for a meeting for a recipient.
     *
     * @return Authorization[]
     */
    public function findRecipientAuthorization(
        int $meetingNumber,
        Member $recipient,
    ): array {
        $qb = $this->createQueryBuilder('a');
        $qb->where('a.meetingNumber = :meetingNumber')
            ->andWhere('a.recipient = :recipient')
            ->andWhere('a.revokedAt IS NULL')
            ->setParameter(
                'meetingNumber',
                $meetingNumber,
            )
            ->setParameter(
                'recipient',
                $recipient->lidnr,
            );

        return $qb->getQuery()->getResult();
    }

    /**
     * Find all authorizations granted by or granted to a specific member. This includes revoked authorizations.
     *
     * @return Authorization[]
     */
    public function findByMember(
        Member $member,
        bool $authorizer,
    ): array {
        $qb = $this->createQueryBuilder('a');

        if ($authorizer) {
            $qb->where('a.authorizer = :authorizer')
                ->setParameter(
                    'authorizer',
                    $member->lidnr,
                );
        } else {
            $qb->where('a.recipient = :recipient')
                ->setParameter(
                    'recipient',
                    $member->lidnr,
                );
        }

        return $qb->getQuery()->getResult();
    }
}
