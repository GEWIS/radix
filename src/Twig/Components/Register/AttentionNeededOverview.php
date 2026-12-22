<?php

declare(strict_types=1);

namespace App\Twig\Components\Register;

use App\Entity\Register\Enums\AttentionReasons;
use App\Entity\Register\Member;
use App\Service\Register\Member as MemberService;
use App\Twig\Components\Application\AbstractPaginatedOverview;
use App\ViewModel\Application\ResultPage;
use Normalizer;
use Override;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveProp;

use function array_filter;
use function array_slice;
use function array_values;
use function count;
use function is_string;
use function mb_stripos;
use function mb_strtolower;
use function preg_replace;
use function trim;

/**
 * The members whose membership is about to run out or whose record is incomplete, and the search that narrows them.
 *
 * The service assembles the whole list in PHP, collecting one group of members per reason and merging the groups, so
 * the window is taken here too: the list is filtered by name and then sliced, and the paging base class clamps the
 * page number. The search folds case and diacritics, so a name typed without accents finds one written with them, as
 * the register's SQL-side unaccent searches do.
 *
 * @extends AbstractPaginatedOverview<array{member: Member, reasons: AttentionReasons[]}>
 */
#[AsLiveComponent(
    name: 'Register:AttentionNeededOverview',
    template: 'components/Register/AttentionNeededOverview.html.twig',
)]
final class AttentionNeededOverview extends AbstractPaginatedOverview
{
    public function __construct(
        private readonly MemberService $memberService,
    ) {
    }

    #[LiveProp(
        writable: true,
        url: true,
        onUpdated: 'onSearchUpdated',
    )]
    public string $search = '';

    /**
     * @var array{
     *     days: int,
     *     rows: array<int, array{member: Member, reasons: AttentionReasons[]}>,
     *     bulk_renewal_shortcuts: array{expiring_active: int[], expiring_non_active: int[]},
     * }|null
     */
    private ?array $attentionResult = null;

    public function onSearchUpdated(): void
    {
        $this->resetToFirstPage();
    }

    /**
     * The member lists behind the two bulk-renewal shortcuts, from the same service pass the rows come from.
     *
     * @return array{expiring_active: int[], expiring_non_active: int[]}
     */
    public function getBulkRenewalShortcuts(): array
    {
        return $this->attention()['bulk_renewal_shortcuts'];
    }

    /**
     * The whole attention list, fetched once per render. The rows, the shortcuts and the window all come from this
     * one service pass, which runs six queries, so a second reader must not run it again.
     *
     * @return array{
     *     days: int,
     *     rows: array<int, array{member: Member, reasons: AttentionReasons[]}>,
     *     bulk_renewal_shortcuts: array{expiring_active: int[], expiring_non_active: int[]},
     * }
     */
    private function attention(): array
    {
        return $this->attentionResult ??= $this->memberService->getMembersRequiringAttention(
            MemberService::EXPIRES_WITHIN_DAYS,
        );
    }

    /**
     * @return ResultPage<array{member: Member, reasons: AttentionReasons[]}>
     */
    #[Override]
    protected function fetchPage(
        int $page,
        int $pageSize,
    ): ResultPage {
        $rows = $this->attention()['rows'];

        $search = trim($this->search);
        if ('' !== $search) {
            $needle = self::foldName($search);
            $rows = array_filter(
                $rows,
                static fn (array $row): bool => false !== mb_stripos(
                    self::foldName($row['member']->getFullName()),
                    $needle,
                ),
            );
        }

        return new ResultPage(
            array_values(
                array_slice(
                    $rows,
                    ($page - 1) * $pageSize,
                    $pageSize,
                ),
            ),
            count($rows),
        );
    }

    /**
     * @return list<mixed>
     */
    #[Override]
    protected function filterKey(): array
    {
        return [
            $this->search,
        ];
    }

    /**
     * Lowercase without diacritics, so that a search without accents finds a name with them, as the register's
     * SQL-side unaccent searches do.
     */
    private static function foldName(
        string $value,
    ): string {
        $folded = preg_replace(
            '/\p{Mn}+/u',
            '',
            Normalizer::normalize(
                $value,
                Normalizer::FORM_D,
            ) ?? $value,
        );

        return mb_strtolower(is_string($folded) ? $folded : $value);
    }
}
