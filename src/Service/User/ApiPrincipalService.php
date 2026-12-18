<?php

declare(strict_types=1);

namespace App\Service\User;

use App\Entity\User\ApiPrincipal;
use App\Repository\User\ApiPrincipalRepository;
use App\Util\Pagination;

use function min;

final readonly class ApiPrincipalService
{
    public function __construct(private ApiPrincipalRepository $apiPrincipalRepository)
    {
    }

    /**
     * @return ApiPrincipal[]
     */
    public function findAll(): array
    {
        return $this->apiPrincipalRepository->findAll();
    }

    /**
     * One page of principals with the numbers the pagination controls need; a page past the end falls back to the
     * last one that exists.
     *
     * @return array{items: ApiPrincipal[], total: int, page: int, totalPages: int}
     */
    public function paginate(
        int $page,
        int $pageSize,
        string $search = '',
    ): array {
        $total = $this->apiPrincipalRepository->countAll($search);
        $totalPages = Pagination::totalPages(
            $total,
            $pageSize,
        );
        $page = min(
            Pagination::page($page),
            $totalPages,
        );

        return [
            'items' => $this->apiPrincipalRepository->findPage(
                ($page - 1) * $pageSize,
                $pageSize,
                $search,
            ),
            'total' => $total,
            'page' => $page,
            'totalPages' => $totalPages,
        ];
    }

    public function find(int $id): ?ApiPrincipal
    {
        return $this->apiPrincipalRepository->find($id);
    }

    public function create(ApiPrincipal $principal): string
    {
        $token = $principal->generateToken();

        $this->apiPrincipalRepository->persist($principal);

        return $token;
    }

    public function save(ApiPrincipal $principal): void
    {
        $this->apiPrincipalRepository->persist($principal);
    }

    public function revoke(ApiPrincipal $principal): void
    {
        $principal->revoke();

        $this->apiPrincipalRepository->persist($principal);
    }
}
