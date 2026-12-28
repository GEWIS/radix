import type { PaginationMeta } from './types.js';

export function isRecord(value: unknown): value is Record<string, unknown> {
    return 'object' === typeof value && null !== value && !Array.isArray(value);
}

export function isPaginationMeta(value: unknown): value is PaginationMeta {
    return isRecord(value)
        && 'number' === typeof value.page
        && 'number' === typeof value.itemsPerPage
        && 'number' === typeof value.totalItems
        && 'number' === typeof value.totalPages;
}
