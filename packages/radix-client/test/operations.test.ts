import { describe, expect, test } from 'bun:test';
import { OPERATIONS } from '../src/generated/operations.js';
import {
    createRadixClient,
    RadixApiError,
    type RadixClient,
} from '../src/index.js';
import {
    errorResponse,
    fakeFetch,
    jsonResponse,
} from './helpers.js';

const COLLECTION_OPERATIONS: Record<string, true> = {
    api_activities: true,
    api_photos_album_photos: true,
    api_boards: true,
    api_bodies: true,
    api_body_members: true,
    api_keyholders: true,
    api_mailing_lists: true,
    api_mailing_list_members: true,
    api_members: true,
    api_members_active: true,
    api_members_birthdays: true,
    api_member_bodies: true,
    api_photos_albums: true,
};

const INVOCATIONS: Record<string, (client: RadixClient) => Promise<unknown>> = {
    api_activities: (client) => client.activities.list(),
    api_activity: (client) => client.activities.get(1),
    api_photos_album_photos: (client) => client.photos.albums.photos(1),
    api_boards: (client) => client.boards.list(),
    api_bodies: (client) => client.bodies.list(),
    api_body: (client) => client.bodies.get(1),
    api_body_members: (client) => client.bodies.members(1),
    example404: (client) => client.examples.notFound(),
    example500: (client) => client.examples.serverError(),
    getBoardFunctions: (client) => client.functions.board(),
    getBodyFunctions: (client) => client.functions.body(),
    getHealthAtRoot: (client) => client.health.legacy(),
    getHealth: (client) => client.health.get(),
    api_keyholders: (client) => client.keyholders.list(),
    api_mailing_lists: (client) => client.mailingLists.list(),
    api_mailing_list: (client) => client.mailingLists.get('leden'),
    api_mailing_list_members: (client) => client.mailingLists.members('leden'),
    api_members: (client) => client.members.list(),
    api_members_active: (client) => client.members.active(),
    api_members_birthdays: (client) => client.members.birthdays(),
    api_member: (client) => client.members.get(1),
    api_member_bodies: (client) => client.members.bodies(1),
    getPhotoImage: (client) => client.photos.image(1, 'w320'),
    api_photos_albums: (client) => client.photos.albums.list(),
    api_photos_album: (client) => client.photos.albums.get(1),
    getAlbumCover: (client) => client.photos.cover(1, 'cover'),
    api_photos_photo_of_the_week: (client) => client.photos.photoOfTheWeek(),
};

describe('documented operations', () => {
    test('every operation has a client method', () => {
        expect(Object.keys(INVOCATIONS).sort()).toEqual(
            OPERATIONS.map((operation) => operation.operationId).sort(),
        );
    });

    for (
        const operation of OPERATIONS
    ) {
        test(`calls ${operation.operationId} at ${operation.method} ${operation.path}`, async () => {
            const fake = fakeFetch(() => {
                if ('example404' === operation.operationId) {
                    return errorResponse(404, 'error-router-no-match', null);
                }

                if ('example500' === operation.operationId) {
                    return errorResponse(500, 'RuntimeException', 'An example exception was thrown.');
                }

                if (operation.path.includes('{variant}')) {
                    return new Response(new Uint8Array([1]), {
                        status: 200,
                        headers: { 'Content-Type': 'image/webp' },
                    });
                }

                if ('getHealth' === operation.operationId || 'getHealthAtRoot' === operation.operationId) {
                    return jsonResponse({
                        status: 'success',
                        healthy: true,
                        sync_paused: false,
                    });
                }

                if ('api_member' === operation.operationId) {
                    return new Response(null, { status: 204 });
                }

                if (COLLECTION_OPERATIONS[operation.operationId]) {
                    return jsonResponse({
                        status: 'success',
                        data: [],
                        meta: {
                            page: 1,
                            itemsPerPage: 100,
                            totalItems: 0,
                            totalPages: 0,
                        },
                    });
                }

                return jsonResponse({
                    status: 'success',
                    data: {},
                });
            });
            const client = createRadixClient({
                token: 'secret-token',
                fetch: fake.fetch,
            });
            const invoke = INVOCATIONS[operation.operationId];

            if (!invoke) {
                throw new Error(`No invocation for ${operation.operationId}`);
            }

            if ('example404' === operation.operationId || 'example500' === operation.operationId) {
                await expect(invoke(client)).rejects.toBeInstanceOf(RadixApiError);
            } else {
                await invoke(client);
            }

            const requestedPath = fake.requests.at(-1)?.url.pathname;
            const expectedPath = new RegExp(
                '^' + operation.path.replace(/\{[^}]+\}/g, '[^/]+').replace(/\//g, '\\/') + '$',
            );

            expect(requestedPath).toBeDefined();
            expect(expectedPath.test(requestedPath ?? '')).toBe(true);
        });
    }
});
