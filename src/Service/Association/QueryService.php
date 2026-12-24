<?php

declare(strict_types=1);

namespace App\Service\Association;

use App\Doctrine\Query\Queryable;
use App\Doctrine\Query\QueryableWalker;
use App\Entity\Association\SavedQuery;
use App\Repository\Association\SavedQueryRepository;
use DateTimeInterface;
use Doctrine\ORM\AbstractQuery;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Exception\ORMException;
use Doctrine\ORM\Query;
use RuntimeException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

use function array_map;
use function explode;
use function preg_match;
use function preg_replace;
use function sprintf;
use function str_replace;

class QueryService
{
    /**
     * Prefixes that a stored query may use to address a projection entity.
     *
     * `db:` was an ORM entity namespace alias, `Report\Model\` the namespace it pointed at. Saved queries are stored
     * verbatim and are years old, so both keep working: they are expanded to the entities' current namespace before
     * the query is passed to the ORM.
     */
    private const array ENTITY_PREFIXES = [
        'db:',
        'Report\\Model\\',
    ];

    private const string ENTITY_NAMESPACE = 'App\\Entity\\Association\\';

    public function __construct(
        private readonly SavedQueryRepository $savedQueryRepository,
        #[Autowire(service: 'doctrine.orm.application_entity_manager')]
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * Get all saved queries.
     *
     * @return SavedQuery[]
     */
    public function getSavedQueries(): array
    {
        return $this->savedQueryRepository->findAll();
    }

    /**
     * Save a query.
     */
    public function save(
        string $name,
        string $category,
        string $query,
    ): SavedQuery {
        // This is an intentional choice to find the query by name
        // (we require unique names even across categories)
        $savedQuery = $this->savedQueryRepository->findByName($name) ?? new SavedQuery();

        $savedQuery->name = $name;
        $savedQuery->category = $category;
        $savedQuery->query = $query;

        $this->savedQueryRepository->persist($savedQuery);

        return $savedQuery;
    }

    public function delete(SavedQuery $savedQuery): void
    {
        $this->savedQueryRepository->remove($savedQuery);
    }

    /**
     * Get a saved query
     */
    public function getSavedQuery(int $id): ?SavedQuery
    {
        return $this->savedQueryRepository->find($id);
    }

    /**
     * Execute a query.
     *
     * @return array<array-key, mixed>
     *
     * @throws ORMException if the query cannot be executed; the caller reports the message on the query field.
     */
    public function execute(string $query): array
    {
        $ormQuery = $this->query($query);

        // The hydration mode belongs to the boundary as much as to the presentation: it is the one mode that leaves
        // `SELECT NEW ...` unhydrated, so no query can have an arbitrary class constructed for it.
        /** @var array<array-key, array<string, mixed>> $rows */
        $rows = $ormQuery->getResult(AbstractQuery::HYDRATE_SCALAR);

        // Scalar hydration still returns the column's PHP type, so a date column arrives as an object. Both the
        // result table and the CSV export print values as they are, which is why they are flattened here rather
        // than in each of them.
        return array_map(
            static fn (array $row): array => array_map(
                static fn (mixed $value): mixed => $value instanceof DateTimeInterface
                    ? $value->format('Y-m-d')
                    : $value,
                $row,
            ),
            $rows,
        );
    }

    /**
     * Check that the query parses and addresses only queryable entities without executing it.
     *
     * @throws ORMException if the query cannot be parsed or addressed; the caller reports the message on the field.
     */
    public function validate(string $query): void
    {
        $this->query($query)->getSQL();
    }

    /**
     * @return Query<int, array<string, mixed>>
     */
    private function query(string $query): Query
    {
        /**
         * TODO: make an InputFilter for this
         */
        $q = '';
        $arr = explode(
            "\n",
            $query,
        );
        foreach ($arr as $line) {
            if (
                preg_match(
                    '/^-- /i',
                    $line,
                )
            ) {
                continue;
            }

            $q .= $line . "\n";
        }

        $dql = str_replace(
            self::ENTITY_PREFIXES,
            self::ENTITY_NAMESPACE,
            $q,
        );

        $ormQuery = $this->entityManager->createQuery($dql);
        // The manager maps the whole site, so what the query may address is decided here rather than by the mapping:
        // the walker runs inside the parser, over the alias map it built, and refuses anything not #[Queryable] as
        // well as anything that writes. Doing it there is what makes a join or a subselect out of the projection just
        // as unreachable as naming the entity outright.
        $ormQuery->setHint(
            Query::HINT_CUSTOM_TREE_WALKERS,
            [QueryableWalker::class],
        );

        return $ormQuery;
    }

    /**
     * Get all entities a query may address.
     *
     * The page lists these beside the editor, and the walker refuses everything else, so both ask the entity itself
     * rather than each keeping their own idea of what the console may reach.
     *
     * @return string[]
     */
    public function getEntities(): array
    {
        $classes = [];
        $metas = $this->entityManager->getMetadataFactory()->getAllMetadata();

        foreach ($metas as $meta) {
            if (!Queryable::isDeclaredOn($meta->getName())) {
                continue;
            }

            $class = preg_replace(
                '/^App\\\\Entity\\\\Association\\\\/',
                'db:',
                $meta->getName(),
            );

            if (null === $class) {
                // preg_replace can only return null on error, so this should never happen.
                throw new RuntimeException(
                    sprintf(
                        'An error occurred while processing entity class "%s"',
                        $meta->getName(),
                    ),
                );
            }

            $classes[] = $class;
        }

        return $classes;
    }
}
