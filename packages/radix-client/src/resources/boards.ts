import type {
    ApiBoardsQuery,
    ApiBoardsStatus200,
} from '../generated/api.js';
import type { RadixTransport } from '../transport.js';
import type {
    CallOptions,
    CollectionItem,
    Page,
} from '../types.js';

export interface BoardsResource {
    list(
        params?: ApiBoardsQuery,
        options?: CallOptions,
    ): Promise<Page<CollectionItem<ApiBoardsStatus200>>>;
    iterate(
        params?: ApiBoardsQuery,
        options?: CallOptions,
    ): AsyncGenerator<CollectionItem<ApiBoardsStatus200>, void, void>;
}

export function createBoardsResource(transport: RadixTransport): BoardsResource {
    return {
        list: (params, options) => transport.collection<ApiBoardsStatus200>('/api/boards', params, options),
        iterate: (params, options) => transport.iterate<ApiBoardsStatus200>('/api/boards', params, options),
    };
}
