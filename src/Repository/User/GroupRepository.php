<?php

declare(strict_types=1);

namespace App\Repository\User;

use App\Entity\Association\Body;
use App\Entity\User\Group;
use App\Entity\User\GroupMembership;
use DateTimeImmutable;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\ORM\Tools\Pagination\Paginator;
use Doctrine\Persistence\ManagerRegistry;
use SortDirection;

use function addcslashes;
use function array_map;
use function array_shift;
use function array_unique;
use function array_values;
use function mb_strtolower;
use function strtolower;
use function trim;

/**
 * @extends ServiceEntityRepository<Group>
 */
class GroupRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct(
            $registry,
            Group::class,
        );
    }

    /**
     * Every group whose body link points at the given body, derived and custom, before the body
     * deletion removes them through the foreign key.
     *
     * @return list<Group>
     */
    public function findByBody(Body $body): array
    {
        return $this->findBy(
            [
                'body' => $body,
            ],
        );
    }

    /**
     * The custom groups of a body, by display name. Derived groups are not looked up here:
     * their membership comes from the register, and the administration lists them through the resolver.
     *
     * @return list<Group>
     */
    public function findCustomByBody(Body $body): array
    {
        return $this->createQueryBuilder('g')
            ->where('g.derived = false')
            ->andWhere('g.body = :body')
            ->setParameter(
                'body',
                $body,
            )
            ->orderBy(
                'g.displayName',
                'ASC',
            )
            ->getQuery()
            ->getResult();
    }

    /**
     * The number of custom groups per body, for the bodies list. Derived groups are not counted.
     *
     * @param list<int> $bodyIds
     *
     * @return array<int, int> body id to custom group count
     */
    public function countCustomByBodyIds(array $bodyIds): array
    {
        if ([] === $bodyIds) {
            return [];
        }

        $rows = $this->createQueryBuilder('g')
            ->select(
                'IDENTITY(g.body) AS bodyId',
                'COUNT(g.id) AS customCount',
            )
            ->where('g.derived = false')
            ->andWhere('g.body IN (:bodyIds)')
            ->setParameter(
                'bodyIds',
                $bodyIds,
            )
            ->groupBy('g.body')
            ->getQuery()
            ->getScalarResult();

        $counts = [];
        foreach ($rows as $row) {
            $counts[(int) $row['bodyId']] = (int) $row['customCount'];
        }

        return $counts;
    }

    /**
     * The membership numbers of a custom group's stored members, without loading the members
     * themselves: the sync resolves them to SCIM ids in one more query.
     *
     * @return list<int>
     */
    public function findMemberLidnrs(Group $group): array
    {
        return array_values(array_map(
            static fn (array $row): int => (int) $row['lidnr'],
            $this->createQueryBuilder('g')
                ->select('IDENTITY(mg.member) AS lidnr')
                ->innerJoin(
                    'g.memberships',
                    'mg',
                )
                ->where('g = :group')
                ->andWhere('mg.member IS NOT NULL')
                ->setParameter(
                    'group',
                    $group,
                )
                ->getQuery()
                ->getScalarResult(),
        ));
    }

    /**
     * The custom groups the member's stored memberships are in, so a sync can reach every group
     * whose membership the member's SCIM id just made resolvable.
     *
     * @return list<array{id: int, sourceKey: ?string}>
     */
    public function findCustomGroupsForMember(int $lidnr): array
    {
        return array_values(array_map(
            static fn (array $row): array => [
                'id' => (int) $row['id'],
                'sourceKey' => null === $row['sourceKey']
                    ? null
                    : (string) $row['sourceKey'],
            ],
            $this->createQueryBuilder('g')
                ->select('g.id AS id')
                ->addSelect('g.sourceKey AS sourceKey')
                ->innerJoin(
                    'g.memberships',
                    'm',
                )
                ->where('g.derived = false')
                ->andWhere('m.member = :lidnr')
                ->setParameter(
                    'lidnr',
                    $lidnr,
                )
                ->getQuery()
                ->getScalarResult(),
        ));
    }

    /**
     * The source keys of every custom group, for the full sweep the administration asks for.
     *
     * @return list<string>
     */
    public function findCustomSourceKeys(): array
    {
        return array_values(array_map(
            static fn (array $row): string => (string) $row['sourceKey'],
            $this->createQueryBuilder('g')
                ->select('g.sourceKey AS sourceKey')
                ->where('g.derived = false')
                ->andWhere('g.sourceKey IS NOT NULL')
                ->getQuery()
                ->getScalarResult(),
        ));
    }

    /**
     * The source keys of every derived group row, so a sweep can remove rows whose source key
     * no longer resolves.
     *
     * @return list<string>
     */
    public function findDerivedSourceKeys(): array
    {
        return array_values(array_map(
            static fn (array $row): string => (string) $row['sourceKey'],
            $this->createQueryBuilder('g')
                ->select('g.sourceKey AS sourceKey')
                ->where('g.derived = true')
                ->andWhere('g.sourceKey IS NOT NULL')
                ->getQuery()
                ->getScalarResult(),
        ));
    }

    /**
     * The association-wide custom groups, the ones linked to no body, for the administration's
     * groups page to paginate: by display name or by the newest push, with a name search.
     *
     * @return Paginator<Group>
     */
    public function paginateUnlinked(
        string $search,
        string $sort,
        string $direction,
        int $page,
        int $pageSize,
    ): Paginator {
        $qb = $this->createQueryBuilder('g')
            ->where('g.derived = false')
            ->andWhere('g.body IS NULL');

        $search = trim($search);
        if ('' !== $search) {
            // The escape list includes the backslash too: PostgreSQL's LIKE reads it as the
            // pattern's escape character, so an unescaped one would change what the search
            // matches.
            $qb->andWhere('LOWER(UNACCENT(g.displayName)) LIKE LOWER(UNACCENT(:needle))')
                ->setParameter(
                    'needle',
                    '%' . addcslashes(
                        mb_strtolower($search),
                        '%_\\',
                    ) . '%',
                );
        }

        $orderField = match ($sort) {
            'synced' => 'g.scimSyncedAt',
            default => 'g.displayName',
        };
        $qb->orderBy(
            $orderField,
            'desc' === strtolower($direction) ? SortDirection::Descending : SortDirection::Ascending,
        );

        $qb->setFirstResult(($page - 1) * $pageSize)->setMaxResults($pageSize);

        return new Paginator($qb);
    }

    /**
     * The member memberships of a group, by membership number, for the group's page to paginate:
     * the memberships that name a member, not the ones that contain a group.
     *
     * @return array{items: list<GroupMembership>, total: int}
     */
    public function paginateMembers(
        Group $group,
        int $page,
        int $pageSize,
    ): array {
        $countQb = $this->membershipsFor($group)
            ->select('COUNT(mg.id)')
            ->andWhere('mg.member IS NOT NULL');
        $total = (int) $countQb->getQuery()->getSingleScalarResult();

        $itemsQb = $this->membershipsFor($group)
            ->innerJoin(
                'mg.member',
                'm',
            )
            ->addSelect('m')
            ->orderBy(
                'm.lidnr',
                SortDirection::Ascending,
            )
            ->setFirstResult(
                ($page - 1) * $pageSize,
            )
            ->setMaxResults(
                $pageSize,
            );

        /** @var list<GroupMembership> $items */
        $items = $itemsQb->getQuery()->getResult();

        return [
            'items' => $items,
            'total' => $total,
        ];
    }

    /**
     * The groups a group contains, by display name, for the group's page to paginate: the
     * memberships that name a group, not the ones that name a member.
     *
     * @return array{items: list<GroupMembership>, total: int}
     */
    public function paginateContainedGroups(
        Group $group,
        int $page,
        int $pageSize,
    ): array {
        $countQb = $this->membershipsFor($group)
            ->select('COUNT(mg.id)')
            ->andWhere('mg.childGroup IS NOT NULL');
        $total = (int) $countQb->getQuery()->getSingleScalarResult();

        $itemsQb = $this->membershipsFor($group)
            ->innerJoin(
                'mg.childGroup',
                'child',
            )
            ->addSelect('child')
            ->orderBy(
                'child.displayName',
                SortDirection::Ascending,
            )
            ->setFirstResult(
                ($page - 1) * $pageSize,
            )
            ->setMaxResults(
                $pageSize,
            );

        /** @var list<GroupMembership> $items */
        $items = $itemsQb->getQuery()->getResult();

        return [
            'items' => $items,
            'total' => $total,
        ];
    }

    /**
     * A query builder rooted at the membership, for one group's memberships. The root is the
     * membership rather than the group: DQL only selects an entity when the selection names a
     * root alias, and the rows the paginators need are the memberships.
     */
    private function membershipsFor(
        Group $group,
    ): QueryBuilder {
        return $this->getEntityManager()
            ->createQueryBuilder()
            ->select('mg')
            ->from(
                GroupMembership::class,
                'mg',
            )
            ->where('mg.group = :group')
            ->setParameter(
                'group',
                $group,
            );
    }

    /**
     * The ids of the groups this one contains, so the administration can walk the containments
     * downwards and refuse to close a cycle.
     *
     * @return list<int>
     */
    public function findChildIds(int $groupId): array
    {
        return array_values(array_map(
            static fn (array $row): int => (int) $row['id'],
            $this->createQueryBuilder('g')
                ->select('IDENTITY(mg.childGroup) AS id')
                ->innerJoin(
                    'g.memberships',
                    'mg',
                )
                ->where('g = :group')
                ->andWhere('mg.childGroup IS NOT NULL')
                ->setParameter(
                    'group',
                    $groupId,
                )
                ->getQuery()
                ->getScalarResult(),
        ));
    }

    /**
     * The source keys of every group that contains this one, at any depth: a change to its
     * membership reaches the groups it composes, because the source contains the union of their
     * memberships. The walk stops at the groups it has already visited, so a containment cycle
     * cannot loop.
     *
     * @return list<string>
     */
    public function findAncestorSourceKeys(int $groupId): array
    {
        $keys = [];
        $seen = [];
        $queue = [$groupId];
        while ([] !== $queue) {
            $currentId = array_shift($queue);
            if (
                null === $currentId
                || isset($seen[$currentId])
            ) {
                continue;
            }

            $seen[$currentId] = true;

            $rows = $this->createQueryBuilder('g')
                ->select('g.id AS id')
                ->addSelect('g.sourceKey AS sourceKey')
                ->innerJoin(
                    'g.memberships',
                    'mg',
                )
                ->where('mg.childGroup = :group')
                ->setParameter(
                    'group',
                    $currentId,
                )
                ->getQuery()
                ->getScalarResult();

            foreach ($rows as $row) {
                $queue[] = (int) $row['id'];
                if (null === $row['sourceKey']) {
                    continue;
                }

                $keys[] = (string) $row['sourceKey'];
            }
        }

        return array_values(
            array_unique($keys),
        );
    }

    /**
     * Whether another group already uses this display name. The source correlates groups by
     * it, so two local groups under one name would converge onto one remote object.
     */
    public function displayNameExists(
        string $displayName,
        ?Group $except,
    ): bool {
        $query = $this->createQueryBuilder('g')
            ->select('COUNT(g.id)')
            ->where('LOWER(g.displayName) = LOWER(:displayName)')
            ->setParameter(
                'displayName',
                $displayName,
            );

        if (
            null !== $except
            && null !== $except->id
        ) {
            $query->andWhere('g != :except')
                ->setParameter(
                    'except',
                    $except,
                );
        }

        return 0 < (int) $query->getQuery()->getSingleScalarResult();
    }

    /**
     * The groups with a recorded SCIM id and a completed push.
     */
    public function countSynced(): int
    {
        return (int) $this->createQueryBuilder('g')
            ->select('COUNT(g.id)')
            ->where('g.scimId IS NOT NULL')
            ->andWhere('g.scimSyncedAt IS NOT NULL')
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * The timestamp of the newest successful group push, or null when no group ever synced.
     */
    public function maxScimSyncedAt(): ?DateTimeImmutable
    {
        $row = $this->createQueryBuilder('g')
            ->select('MAX(g.scimSyncedAt) AS lastSyncedAt')
            ->getQuery()
            ->getSingleResult();

        // An aggregate loses the column's type mapping and comes back as a string.
        if (null === $row['lastSyncedAt']) {
            return null;
        }

        return new DateTimeImmutable($row['lastSyncedAt']);
    }
}
