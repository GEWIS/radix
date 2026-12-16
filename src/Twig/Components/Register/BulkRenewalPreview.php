<?php

declare(strict_types=1);

namespace App\Twig\Components\Register;

use App\Entity\Register\Enums\MembershipTypes;
use App\Entity\User\Enums\UserRoles;
use App\Twig\Components\Application\AbstractPaginatedOverview;
use App\ViewModel\Application\ResultPage;
use Override;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveProp;

use function array_filter;
use function array_slice;
use function count;
use function is_array;
use function json_decode;

use const JSON_THROW_ON_ERROR;

/**
 * The preview of a bulk renewal, paginated like every other overview of the register.
 *
 * The rows arrive ready-made from the controller, which computes the preview once per render: the members on them
 * are entities and are not serialized into the component snapshot, so what pages here is plain rows.
 *
 * @extends AbstractPaginatedOverview<array<string, mixed>>
 */
#[AsLiveComponent(
    name: 'Register:BulkRenewalPreview',
    template: 'components/Register/BulkRenewalPreview.html.twig',
)]
#[IsGranted(UserRoles::RegisterReadOnly->value)]
final class BulkRenewalPreview extends AbstractPaginatedOverview
{
    /**
     * The preview rows as JSON. A component snapshot carries them between page changes, and a string dehydrates
     * where an array of rows does not.
     */
    #[LiveProp]
    public string $rowsJson = '[]';

    /** The membership type as its value: an enum prop would not dehydrate into the snapshot. */
    #[LiveProp]
    public ?string $membershipType = null;

    /** @var list<array<string, mixed>>|null */
    private ?array $rows = null;

    /**
     * @return list<array<string, mixed>>
     */
    private function decodedRows(): array
    {
        if (null === $this->rows) {
            $decoded = json_decode(
                $this->rowsJson,
                true,
                512,
                JSON_THROW_ON_ERROR,
            );
            /** @var list<array<string, mixed>> $decoded */
            $decoded = is_array($decoded)
                ? $decoded
                : [];
            $this->rows = $decoded;
        }

        return $this->rows;
    }

    public function getNewType(): ?MembershipTypes
    {
        return null === $this->membershipType
            ? null
            : MembershipTypes::tryFrom($this->membershipType);
    }

    /**
     * @return ResultPage<array<string, mixed>>
     */
    #[Override]
    protected function fetchPage(
        int $page,
        int $pageSize,
    ): ResultPage {
        return new ResultPage(
            array_slice(
                $this->decodedRows(),
                ($page - 1) * $pageSize,
                $pageSize,
            ),
            count($this->decodedRows()),
        );
    }

    /**
     * The rows are props of this render and cannot change during it: the only state a page change writes is
     * the page itself, which the base class already keys on.
     *
     * @return list<mixed>
     */
    #[Override]
    protected function filterKey(): array
    {
        return [];
    }

    public function getValidCount(): int
    {
        return count(
            array_filter(
                $this->decodedRows(),
                static fn (array $row): bool => $row['valid'],
            ),
        );
    }

    public function getInvalidCount(): int
    {
        return count($this->decodedRows()) - $this->getValidCount();
    }
}
