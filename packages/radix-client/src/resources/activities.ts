import type {
    ApiActivitiesQuery,
    ApiActivitiesStatus200,
    ApiActivityPath,
    ApiActivityStatus200,
} from '../generated/api.js';
import type { RadixTransport } from '../transport.js';
import type {
    CallOptions,
    CollectionItem,
    DataOf,
    Page,
} from '../types.js';
import { pathSegment } from './segment.js';

export interface ActivitiesResource {
    list(
        params?: ApiActivitiesQuery,
        options?: CallOptions,
    ): Promise<Page<CollectionItem<ApiActivitiesStatus200>>>;
    get(
        id: ApiActivityPath['id'],
        options?: CallOptions,
    ): Promise<DataOf<ApiActivityStatus200>>;
    iterate(
        params?: ApiActivitiesQuery,
        options?: CallOptions,
    ): AsyncGenerator<CollectionItem<ApiActivitiesStatus200>, void, void>;
}

export function createActivitiesResource(transport: RadixTransport): ActivitiesResource {
    return {
        list: (params, options) => transport.collection<ApiActivitiesStatus200>('/api/activities', params, options),
        get: (id, options) => transport.single<ApiActivityStatus200>(
            `/api/activities/${pathSegment(id)}`,
            options,
        ),
        iterate: (params, options) => transport.iterate<ApiActivitiesStatus200>('/api/activities', params, options),
    };
}
