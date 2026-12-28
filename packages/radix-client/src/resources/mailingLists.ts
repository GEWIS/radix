import type {
    ApiMailingListMembersPath,
    ApiMailingListMembersQuery,
    ApiMailingListMembersStatus200,
    ApiMailingListPath,
    ApiMailingListsQuery,
    ApiMailingListsStatus200,
    ApiMailingListStatus200,
} from '../generated/api.js';
import type { RadixTransport } from '../transport.js';
import type {
    CallOptions,
    CollectionItem,
    DataOf,
    Page,
} from '../types.js';
import { pathSegment } from './segment.js';

export interface MailingListsResource {
    list(
        params?: ApiMailingListsQuery,
        options?: CallOptions,
    ): Promise<Page<CollectionItem<ApiMailingListsStatus200>>>;
    iterate(
        params?: ApiMailingListsQuery,
        options?: CallOptions,
    ): AsyncGenerator<CollectionItem<ApiMailingListsStatus200>, void, void>;
    get(
        name: ApiMailingListPath['name'],
        options?: CallOptions,
    ): Promise<DataOf<ApiMailingListStatus200>>;
    members(
        name: ApiMailingListMembersPath['name'],
        params?: ApiMailingListMembersQuery,
        options?: CallOptions,
    ): Promise<Page<CollectionItem<ApiMailingListMembersStatus200>>>;
    membersIterate(
        name: ApiMailingListMembersPath['name'],
        params?: ApiMailingListMembersQuery,
        options?: CallOptions,
    ): AsyncGenerator<CollectionItem<ApiMailingListMembersStatus200>, void, void>;
}

export function createMailingListsResource(transport: RadixTransport): MailingListsResource {
    return {
        list: (params, options) => transport.collection<ApiMailingListsStatus200>('/api/mailing-lists', params, options),
        iterate: (params, options) => transport.iterate<ApiMailingListsStatus200>('/api/mailing-lists', params, options),
        get: (name, options) => transport.single<ApiMailingListStatus200>(
            `/api/mailing-lists/${pathSegment(name)}`,
            options,
        ),
        members: (name, params, options) => transport.collection<ApiMailingListMembersStatus200>(
            `/api/mailing-lists/${pathSegment(name)}/members`,
            params,
            options,
        ),
        membersIterate: (name, params, options) => transport.iterate<ApiMailingListMembersStatus200>(
            `/api/mailing-lists/${pathSegment(name)}/members`,
            params,
            options,
        ),
    };
}
