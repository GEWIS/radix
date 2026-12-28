import type {
    ApiMemberBodiesPath,
    ApiMemberBodiesQuery,
    ApiMemberBodiesStatus200,
    ApiMemberPath,
    ApiMembersActiveQuery,
    ApiMembersActiveStatus200,
    ApiMembersBirthdaysQuery,
    ApiMembersBirthdaysStatus200,
    ApiMembersQuery,
    ApiMembersStatus200,
    ApiMemberStatus200,
} from '../generated/api.js';
import type { RadixTransport } from '../transport.js';
import type {
    CallOptions,
    CollectionItem,
    DataOf,
    Page,
} from '../types.js';
import { pathSegment } from './segment.js';

export interface MembersResource {
    list(
        params?: ApiMembersQuery,
        options?: CallOptions,
    ): Promise<Page<CollectionItem<ApiMembersStatus200>>>;
    active(
        params?: ApiMembersActiveQuery,
        options?: CallOptions,
    ): Promise<Page<CollectionItem<ApiMembersActiveStatus200>>>;
    activeIterate(
        params?: ApiMembersActiveQuery,
        options?: CallOptions,
    ): AsyncGenerator<CollectionItem<ApiMembersActiveStatus200>, void, void>;
    birthdays(
        params?: ApiMembersBirthdaysQuery,
        options?: CallOptions,
    ): Promise<Page<CollectionItem<ApiMembersBirthdaysStatus200>>>;
    birthdaysIterate(
        params?: ApiMembersBirthdaysQuery,
        options?: CallOptions,
    ): AsyncGenerator<CollectionItem<ApiMembersBirthdaysStatus200>, void, void>;
    get(
        lidnr: ApiMemberPath['lidnr'],
        options?: CallOptions,
    ): Promise<DataOf<ApiMemberStatus200> | null>;
    bodies(
        lidnr: ApiMemberBodiesPath['lidnr'],
        params?: ApiMemberBodiesQuery,
        options?: CallOptions,
    ): Promise<Page<CollectionItem<ApiMemberBodiesStatus200>>>;
    bodiesIterate(
        lidnr: ApiMemberBodiesPath['lidnr'],
        params?: ApiMemberBodiesQuery,
        options?: CallOptions,
    ): AsyncGenerator<CollectionItem<ApiMemberBodiesStatus200>, void, void>;
    iterate(
        params?: ApiMembersQuery,
        options?: CallOptions,
    ): AsyncGenerator<CollectionItem<ApiMembersStatus200>, void, void>;
}

export function createMembersResource(transport: RadixTransport): MembersResource {
    return {
        list: (params, options) => transport.collection<ApiMembersStatus200>('/api/members', params, options),
        active: (params, options) => transport.collection<ApiMembersActiveStatus200>('/api/members/active', params, options),
        activeIterate: (params, options) => transport.iterate<ApiMembersActiveStatus200>('/api/members/active', params, options),
        birthdays: (params, options) => transport.collection<ApiMembersBirthdaysStatus200>('/api/members/birthdays', params, options),
        birthdaysIterate: (params, options) => transport.iterate<ApiMembersBirthdaysStatus200>('/api/members/birthdays', params, options),
        get: (lidnr, options) => transport.optionalSingle<ApiMemberStatus200>(
            `/api/members/${pathSegment(lidnr)}`,
            options,
        ),
        bodies: (lidnr, params, options) => transport.collection<ApiMemberBodiesStatus200>(
            `/api/members/${pathSegment(lidnr)}/bodies`,
            params,
            options,
        ),
        bodiesIterate: (lidnr, params, options) => transport.iterate<ApiMemberBodiesStatus200>(
            `/api/members/${pathSegment(lidnr)}/bodies`,
            params,
            options,
        ),
        iterate: (params, options) => transport.iterate<ApiMembersStatus200>('/api/members', params, options),
    };
}
