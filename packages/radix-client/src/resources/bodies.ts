import type {
    ApiBodiesQuery,
    ApiBodiesStatus200,
    ApiBodyMembersPath,
    ApiBodyMembersQuery,
    ApiBodyMembersStatus200,
    ApiBodyPath,
    ApiBodyStatus200,
} from '../generated/api.js';
import type { RadixTransport } from '../transport.js';
import type {
    CallOptions,
    CollectionItem,
    DataOf,
    Page,
} from '../types.js';
import { pathSegment } from './segment.js';

export interface BodiesResource {
    list(
        params?: ApiBodiesQuery,
        options?: CallOptions,
    ): Promise<Page<CollectionItem<ApiBodiesStatus200>>>;
    iterate(
        params?: ApiBodiesQuery,
        options?: CallOptions,
    ): AsyncGenerator<CollectionItem<ApiBodiesStatus200>, void, void>;
    get(
        id: ApiBodyPath['id'],
        options?: CallOptions,
    ): Promise<DataOf<ApiBodyStatus200>>;
    members(
        id: ApiBodyMembersPath['id'],
        params?: ApiBodyMembersQuery,
        options?: CallOptions,
    ): Promise<Page<CollectionItem<ApiBodyMembersStatus200>>>;
    membersIterate(
        id: ApiBodyMembersPath['id'],
        params?: ApiBodyMembersQuery,
        options?: CallOptions,
    ): AsyncGenerator<CollectionItem<ApiBodyMembersStatus200>, void, void>;
}

export function createBodiesResource(transport: RadixTransport): BodiesResource {
    return {
        list: (params, options) => transport.collection<ApiBodiesStatus200>('/api/bodies', params, options),
        iterate: (params, options) => transport.iterate<ApiBodiesStatus200>('/api/bodies', params, options),
        get: (id, options) => transport.single<ApiBodyStatus200>(
            `/api/bodies/${pathSegment(id)}`,
            options,
        ),
        members: (id, params, options) => transport.collection<ApiBodyMembersStatus200>(
            `/api/bodies/${pathSegment(id)}/members`,
            params,
            options,
        ),
        membersIterate: (id, params, options) => transport.iterate<ApiBodyMembersStatus200>(
            `/api/bodies/${pathSegment(id)}/members`,
            params,
            options,
        ),
    };
}
