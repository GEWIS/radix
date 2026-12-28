import type { PaginationMeta } from './generated/api.js';

export type {
    Activity,
    AlbumPhoto,
    BoardMember,
    Body,
    BodyMember,
    FunctionList,
    Health,
    Keyholder,
    MailingList,
    MailingListMember,
    Member,
    MemberBody,
    PaginationMeta,
    PhotoAlbum,
    PhotoOfTheWeek,
    ResponseError,
    ResponseStatusEnum,
} from './generated/api.js';

export type DataOf<Response> =
    Response extends { data: infer Data } ? Data : never;

export type CollectionItem<Response> =
    DataOf<Response> extends readonly (infer Item)[] ? Item : never;

export interface Page<T> {
    data: T[];
    meta: PaginationMeta;
}

export interface BinaryResponse {
    data: Uint8Array;
    contentType: string;
}

export interface CallOptions {
    signal?: AbortSignal;
}
