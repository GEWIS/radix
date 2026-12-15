<?php

declare(strict_types=1);

namespace App\Twig\Components\Application;

use App\Entity\Application\LabelInterface;
use App\Repository\Application\LabelRepositoryInterface;

use function array_filter;
use function array_intersect;
use function array_map;
use function array_values;
use function explode;
use function is_array;
use function strval;

/**
 * The label filter of an overview: the labels offered in the panel, and the ids selected in it. The consuming
 * component must provide a promoted `private readonly RequestStack $requestStack` for {@see self::labelsFromQuery()}.
 */
trait FiltersLabelsTrait
{
    /** @var LabelInterface[]|null */
    private ?array $labels = null;

    abstract protected function labelRepository(): LabelRepositoryInterface;

    /**
     * The filter panel reads this twice (once to check whether to render the block, once for the checkboxes), so it is
     * fetched once per render, with the localised names the checkboxes are labelled with.
     *
     * @return LabelInterface[]
     */
    public function getLabels(): array
    {
        return $this->labels ??= $this->offeredLabels();
    }

    /**
     * The labels this overview offers in its filter, fetched once per render.
     *
     * @return LabelInterface[]
     */
    protected function offeredLabels(): array
    {
        return $this->labelRepository()->findActiveWithName();
    }

    /**
     * A retired label is no longer offered, so an id that names one is dropped rather than left filtering the list.
     * The panel is `data-live-ignore` and shows only the labels that are offered, so a filter it cannot show is one
     * the reader cannot clear.
     *
     * @param int[] $ids
     *
     * @return int[]
     */
    private function offeredLabelIds(array $ids): array
    {
        if ([] === $ids) {
            return [];
        }

        return array_values(array_intersect(
            $ids,
            array_map(
                static fn (LabelInterface $label): int => (int) $label->id,
                $this->getLabels(),
            ),
        ));
    }

    /**
     * The label ids selected in the query string, or an empty list when there is no `?labels=`.
     *
     * ux-live-component v3 hydrates scalar url-mapped props server-side but leaves an array prop ({@see
     * $labelFilters}) empty, and the filter panel is `data-live-ignore`, so the client-side sync never restores the
     * checkboxes. Reading the ids at mount time pre-selects them when the page is loaded from a shared or reloaded
     * `?labels=` URL. Runs only on the initial render, not on live re-renders.
     *
     * @return int[]
     */
    protected function labelsFromQuery(): array
    {
        $request = $this->requestStack->getCurrentRequest();
        if (
            null === $request
            || !$request->query->has('labels')
        ) {
            return [];
        }

        $raw = $request->query->all()['labels'];
        $values = is_array($raw)
            ? $raw
            : explode(
                ',',
                strval($raw),
            );

        return $this->offeredLabelIds(self::positiveIntIds($values));
    }

    /**
     * Normalise a raw list of label-id values into a clean, re-indexed list of positive ints (dropping blanks, zero
     * and negatives). Shared by the query-string parsing in mount() and the application of the filter, so the two can
     * never differ.
     *
     * @param array<mixed> $values
     *
     * @return int[]
     */
    private static function positiveIntIds(array $values): array
    {
        return array_values(
            array_filter(
                array_map(
                    'intval',
                    $values,
                ),
                static fn (int $id): bool => $id > 0,
            ),
        );
    }
}
