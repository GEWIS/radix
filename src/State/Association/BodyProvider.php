<?php

declare(strict_types=1);

namespace App\State\Association;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use App\ApiResource\Association\Body as BodyResource;
use App\Entity\Association\Body;
use App\Entity\Register\Enums\BodyTypes;
use App\Repository\Association\BodyRepository;
use App\State\Api\CollectionPagination;
use App\Util\Application\QueryValue;
use DateTimeInterface;
use Override;
use Symfony\Component\HttpFoundation\Request;

use function assert;
use function is_numeric;
use function iterator_to_array;

/**
 * @implements ProviderInterface<BodyResource>
 */
final readonly class BodyProvider implements ProviderInterface
{
    public function __construct(
        private BodyRepository $bodyRepository,
        private CollectionPagination $pagination,
    ) {
    }

    /**
     * @param array<string, mixed> $uriVariables
     * @param array<string, mixed> $context
     */
    #[Override]
    public function provide(
        Operation $operation,
        array $uriVariables = [],
        array $context = [],
    ): object|array|null {
        $request = $context['request'] ?? null;

        return match ($operation->getName()) {
            BodyResource::OPERATION_COLLECTION => $this->all(
                $operation,
                $context,
                BodyTypes::tryFrom(QueryValue::text(
                    $request instanceof Request ? $request : null,
                    'type',
                )),
                QueryValue::isSet(
                    $request instanceof Request ? $request : null,
                    'includeAbrogated',
                ),
            ),
            default => $this->one($uriVariables),
        };
    }

    /**
     * @param array<string, mixed> $context
     *
     * @return iterable<array-key, BodyResource>
     */
    private function all(
        Operation $operation,
        array $context,
        ?BodyTypes $type,
        bool $includeAbrogated,
    ): iterable {
        $window = $this->pagination->window(
            $operation,
            $context,
        );
        $page = $window[0];
        $limit = $window[2];

        $paginator = $this->bodyRepository->paginateBodies(
            $type,
            $includeAbrogated,
            $page,
            $limit,
        );

        return $this->pagination->paginator(
            $this->resources(
                iterator_to_array(
                    $paginator->getIterator(),
                    false,
                ),
            ),
            $page,
            $limit,
            $paginator->count(),
        );
    }

    /**
     * @param array<string, mixed> $uriVariables
     */
    private function one(array $uriVariables): ?BodyResource
    {
        $id = $uriVariables['id'] ?? null;

        if (!is_numeric($id)) {
            return null;
        }

        $body = $this->bodyRepository->find((int) $id);

        if (null === $body) {
            return null;
        }

        return $this->resource($body);
    }

    /**
     * @param iterable<array-key, Body> $bodies
     *
     * @return list<BodyResource>
     */
    private function resources(iterable $bodies): array
    {
        $resources = [];

        foreach ($bodies as $body) {
            $resources[] = $this->resource($body);
        }

        return $resources;
    }

    private function resource(Body $body): BodyResource
    {
        $id = $body->id;
        assert(null !== $id);

        return new BodyResource(
            id: $id,
            abbreviation: $body->abbr,
            name: $body->name,
            type: $body->type->value,
            foundationDate: $body->foundationDate->format(DateTimeInterface::ATOM),
            abrogationDate: $body->abrogationDate?->format(DateTimeInterface::ATOM),
            active: !$body->isAbrogated(),
        );
    }
}
