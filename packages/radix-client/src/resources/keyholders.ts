import type {
    ApiKeyholdersQuery,
    ApiKeyholdersStatus200,
} from '../generated/api.js';
import type { RadixTransport } from '../transport.js';
import type {
    CallOptions,
    CollectionItem,
    Page,
} from '../types.js';

export interface KeyholdersResource {
    list(
        params?: ApiKeyholdersQuery,
        options?: CallOptions,
    ): Promise<Page<CollectionItem<ApiKeyholdersStatus200>>>;
    iterate(
        params?: ApiKeyholdersQuery,
        options?: CallOptions,
    ): AsyncGenerator<CollectionItem<ApiKeyholdersStatus200>, void, void>;
}

export function createKeyholdersResource(transport: RadixTransport): KeyholdersResource {
    return {
        list: (params, options) => transport.collection<ApiKeyholdersStatus200>('/api/keyholders', params, options),
        iterate: (params, options) => transport.iterate<ApiKeyholdersStatus200>('/api/keyholders', params, options),
    };
}
