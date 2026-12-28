import { API_VERSION } from './generated/version.js';
import {
    createActivitiesResource,
    type ActivitiesResource,
} from './resources/activities.js';
import {
    createBoardsResource,
    type BoardsResource,
} from './resources/boards.js';
import {
    createBodiesResource,
    type BodiesResource,
} from './resources/bodies.js';
import {
    createExamplesResource,
    type ExamplesResource,
} from './resources/examples.js';
import {
    createFunctionsResource,
    type FunctionsResource,
} from './resources/functions.js';
import {
    createHealthResource,
    type HealthResource,
} from './resources/health.js';
import {
    createKeyholdersResource,
    type KeyholdersResource,
} from './resources/keyholders.js';
import {
    createMailingListsResource,
    type MailingListsResource,
} from './resources/mailingLists.js';
import {
    createMembersResource,
    type MembersResource,
} from './resources/members.js';
import {
    createPhotosResource,
    type PhotosResource,
} from './resources/photos.js';
import { RadixTransport } from './transport.js';

export { RadixApiError } from './errors.js';
export { API_VERSION } from './generated/version.js';
export type {
    Activity,
    AlbumPhoto,
    BinaryResponse,
    BoardMember,
    Body,
    BodyMember,
    CallOptions,
    CollectionItem,
    DataOf,
    FunctionList,
    Health,
    Keyholder,
    MailingList,
    MailingListMember,
    Member,
    MemberBody,
    Page,
    PaginationMeta,
    PhotoAlbum,
    PhotoOfTheWeek,
    ResponseError,
    ResponseStatusEnum,
} from './types.js';
export type { ActivitiesResource } from './resources/activities.js';
export type { BoardsResource } from './resources/boards.js';
export type { BodiesResource } from './resources/bodies.js';
export type { ExamplesResource } from './resources/examples.js';
export type { FunctionsResource } from './resources/functions.js';
export type { HealthResource } from './resources/health.js';
export type { KeyholdersResource } from './resources/keyholders.js';
export type { MailingListsResource } from './resources/mailingLists.js';
export type { MembersResource } from './resources/members.js';
export type { PhotosResource, PhotoAlbumsResource } from './resources/photos.js';

export interface CreateRadixClientOptions {
    token: string;
    baseUrl?: string;
    apiVersion?: string;
    fetch?: typeof globalThis.fetch;
}

export interface RadixClient {
    readonly apiVersion: string;
    readonly activities: ActivitiesResource;
    readonly boards: BoardsResource;
    readonly bodies: BodiesResource;
    readonly examples: ExamplesResource;
    readonly functions: FunctionsResource;
    readonly health: HealthResource;
    readonly keyholders: KeyholdersResource;
    readonly mailingLists: MailingListsResource;
    readonly members: MembersResource;
    readonly photos: PhotosResource;
}

export function createRadixClient(
    options: CreateRadixClientOptions,
): RadixClient {
    const apiVersion = options.apiVersion ?? API_VERSION;
    const transport = new RadixTransport({
        token: options.token,
        baseUrl: options.baseUrl,
        apiVersion,
        fetch: options.fetch,
    });

    return {
        apiVersion,
        activities: createActivitiesResource(transport),
        boards: createBoardsResource(transport),
        bodies: createBodiesResource(transport),
        examples: createExamplesResource(transport),
        functions: createFunctionsResource(transport),
        health: createHealthResource(transport),
        keyholders: createKeyholdersResource(transport),
        mailingLists: createMailingListsResource(transport),
        members: createMembersResource(transport),
        photos: createPhotosResource(transport),
    };
}
