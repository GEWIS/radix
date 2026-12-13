<?php

declare(strict_types=1);

namespace App\Repository\Frontpage;

use App\Entity\Association\AssociationYear;
use App\Entity\Frontpage\Enums\NewsCategory;
use App\Entity\Frontpage\NewsItem;
use DateTimeImmutable;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\QueryBuilder;
use Doctrine\ORM\Tools\Pagination\Paginator;
use Doctrine\Persistence\ManagerRegistry;
use SortDirection;

use function addcslashes;
use function array_keys;
use function mb_strtolower;
use function rsort;
use function sprintf;
use function trim;

/**
 * @extends ServiceEntityRepository<NewsItem>
 */
class NewsItemRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct(
            $registry,
            NewsItem::class,
        );
    }

    /**
     * What the board pinned first, then everything else newest first.
     *
     * @return NewsItem[]
     */
    public function findFeed(int $limit = 6): array
    {
        return $this->feedQuery()
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    /**
     * @return Paginator<NewsItem>
     */
    public function getPaginatorAdapter(
        int $page = 1,
        int $limit = 15,
    ): Paginator {
        $paginator = new Paginator($this->feedQuery());
        $paginator->getQuery()
            ->setFirstResult($limit * ($page - 1))
            ->setMaxResults($limit);

        return $paginator;
    }

    /**
     * The archive, newest first, narrowed by the reader's filters. Nothing is pinned to the top here: the archive is
     * read by date, and an item pinned above the months it belongs to would appear under the wrong one.
     *
     * @return Paginator<NewsItem>
     */
    public function findForOverview(
        ?int $year,
        ?NewsCategory $category,
        string $search,
        string $locale,
        int $limit,
    ): Paginator {
        $builder = $this->createQueryBuilder('newsItem')
            ->orderBy(
                'newsItem.date',
                SortDirection::Descending,
            )
            ->setMaxResults($limit);

        if (null !== $category) {
            $builder->andWhere('newsItem.category = :category')
                ->setParameter(
                    'category',
                    $category->value,
                );
        }

        if (null !== $year) {
            $associationYear = AssociationYear::fromYear($year);
            $builder->andWhere('newsItem.date BETWEEN :yearStart AND :yearEnd')
                ->setParameter(
                    'yearStart',
                    $associationYear->getStartDate(),
                    Types::DATE_IMMUTABLE,
                )
                ->setParameter(
                    'yearEnd',
                    $associationYear->getEndDate(),
                    Types::DATE_IMMUTABLE,
                );
        }

        $search = trim($search);
        if ('' !== $search) {
            $value = 'nl' === $locale
                ? 'valueNL'
                : 'valueEN';
            // Only the language being read in is searched: an item found on words the reader cannot see on the page
            // appears not to match at all.
            $builder->leftJoin(
                'newsItem.title',
                'title',
            )
                ->leftJoin(
                    'newsItem.content',
                    'content',
                );
            // The wildcards in what was typed are escaped so they are matched as the characters they are.
            $builder->andWhere(
                'LOWER(UNACCENT(title.' . $value . ')) LIKE LOWER(UNACCENT(:needle))'
                . ' OR LOWER(UNACCENT(content.' . $value . ')) LIKE LOWER(UNACCENT(:needle))',
            )
                ->setParameter(
                    'needle',
                    '%' . addcslashes(
                        mb_strtolower($search),
                        '%_',
                    ) . '%',
                );
        }

        return new Paginator($builder);
    }

    /**
     * The association years that have news in them, newest first, for the year switcher.
     *
     * @return int[]
     */
    public function findYears(): array
    {
        // Aggregated to distinct year-month pairs, so the switcher costs a handful of rows however much news there is.
        /** @var list<array{y: int|string, m: int|string}> $rows */
        $rows = $this->createQueryBuilder('newsItem')
            ->select(
                'YEAR(newsItem.date) AS y',
                'MONTH(newsItem.date) AS m',
            )
            ->distinct()
            ->getQuery()
            ->getResult();

        $years = [];
        foreach ($rows as $row) {
            $month = new DateTimeImmutable(sprintf(
                '%d-%d-15',
                $row['y'],
                $row['m'],
            ));
            $years[AssociationYear::fromDate($month)->getYear()] = true;
        }

        $years = array_keys($years);
        rsort($years);

        return $years;
    }

    private function feedQuery(): QueryBuilder
    {
        return $this->createQueryBuilder('newsItem')
            ->addOrderBy(
                'newsItem.pinned',
                SortDirection::Descending,
            )
            ->addOrderBy(
                'newsItem.date',
                SortDirection::Descending,
            );
    }
}
