import { describe, expect, test } from 'bun:test';
import {
    API_VERSION,
    createRadixClient,
    RadixApiError,
} from '../src/index.js';
import {
    errorResponse,
    fakeFetch,
    jsonResponse,
} from './helpers.js';

describe('client request behaviour', () => {
    test('sends the bearer token, contract version and JSON accept header', async () => {
        const fake = fakeFetch(() => jsonResponse({
            status: 'success',
            data: { id: 42 },
        }));
        const client = createRadixClient({
            token: 'secret-token',
            fetch: fake.fetch,
        });

        const activity = await client.activities.get(42);

        expect(activity).toEqual({ id: 42 });
        expect(fake.requests).toHaveLength(1);

        const request = fake.requests[0];

        if (!request) {
            throw new Error('No request was recorded.');
        }

        expect(String(request.url)).toBe('https://gewis.nl/api/activities/42');
        expect(request.headers.get('Authorization')).toBe('Bearer secret-token');
        expect(request.headers.get('X-Api-Version')).toBe(API_VERSION);
        expect(request.headers.get('Accept')).toBe('application/json');
    });

    test('allows a different base URL and contract version per client', async () => {
        const fake = fakeFetch(() => jsonResponse({
            status: 'success',
            data: [],
            meta: {
                page: 1,
                itemsPerPage: 100,
                totalItems: 0,
                totalPages: 0,
            },
        }));
        const client = createRadixClient({
            token: 'secret-token',
            baseUrl: 'https://test.gewis.nl/',
            apiVersion: '5.1.0',
            fetch: fake.fetch,
        });

        await client.activities.list();

        expect(client.apiVersion).toBe('5.1.0');
        expect(String(fake.requests[0]?.url)).toBe('https://test.gewis.nl/api/activities');
        expect(fake.requests[0]?.headers.get('X-Api-Version')).toBe('5.1.0');
    });

    test('serialises query values and leaves undefined parameters out', async () => {
        const fake = fakeFetch(() => jsonResponse({
            status: 'success',
            data: [],
            meta: {
                page: 2,
                itemsPerPage: 25,
                totalItems: 0,
                totalPages: 0,
            },
        }));
        const client = createRadixClient({
            token: 'secret-token',
            fetch: fake.fetch,
        });

        await client.activities.list({
            past: true,
            category: 'social drink',
            body: 3,
            page: 2,
            itemsPerPage: 25,
        });

        const url = fake.requests[0]?.url;

        expect(url?.searchParams.get('past')).toBe('true');
        expect(url?.searchParams.get('category')).toBe('social drink');
        expect(url?.searchParams.get('body')).toBe('3');
        expect(url?.searchParams.get('page')).toBe('2');
        expect(url?.searchParams.get('itemsPerPage')).toBe('25');
    });

    test('returns null for a 204 response', async () => {
        const fake = fakeFetch(() => new Response(null, { status: 204 }));
        const client = createRadixClient({
            token: 'secret-token',
            fetch: fake.fetch,
        });

        expect(await client.members.get(9999)).toBeNull();
    });

    test('throws envelope errors as RadixApiError', async () => {
        const fake = fakeFetch(() => errorResponse(
            403,
            'User\\Model\\Exception\\NotAllowed',
            'Permission `members_read` is needed but is not currently granted.',
        ));
        const client = createRadixClient({
            token: 'secret-token',
            fetch: fake.fetch,
        });

        const error = await client.bodies.list().catch((caught: unknown) => caught);

        expect(error).toBeInstanceOf(RadixApiError);

        if (!(error instanceof RadixApiError)) {
            throw new Error('Expected RadixApiError.');
        }

        expect(error.status).toBe(403);
        expect(error.type).toBe('User\\Model\\Exception\\NotAllowed');
        expect(error.exception).toBe('Permission `members_read` is needed but is not currently granted.');
        expect(error.message).toBe('Permission `members_read` is needed but is not currently granted.');
        expect(error.retryAfter).toBeNull();
    });

    test('reads Retry-After on a rate limit error', async () => {
        const fake = fakeFetch(() => errorResponse(
            429,
            'error-rate-limited',
            'Too many requests.',
            { 'Retry-After': '12' },
        ));
        const client = createRadixClient({
            token: 'secret-token',
            fetch: fake.fetch,
        });

        const error = await client.bodies.list().catch((caught: unknown) => caught);

        expect(error).toBeInstanceOf(RadixApiError);

        if (!(error instanceof RadixApiError)) {
            throw new Error('Expected RadixApiError.');
        }

        expect(error.status).toBe(429);
        expect(error.retryAfter).toBe(12);
    });

    test('handles an empty 401 response', async () => {
        const fake = fakeFetch(() => new Response(null, { status: 401 }));
        const client = createRadixClient({
            token: 'unknown-token',
            fetch: fake.fetch,
        });

        const error = await client.health.get().catch((caught: unknown) => caught);

        expect(error).toBeInstanceOf(RadixApiError);

        if (!(error instanceof RadixApiError)) {
            throw new Error('Expected RadixApiError.');
        }

        expect(error.status).toBe(401);
        expect(error.type).toBeNull();
        expect(error.exception).toBeNull();
        expect(error.message).toBe('HTTP 401');
    });

    test('yields items across pages while preserving query parameters', async () => {
        const fake = fakeFetch((request) => {
            const page = Number(request.url.searchParams.get('page') ?? '1');

            if (1 === page) {
                return jsonResponse({
                    status: 'success',
                    data: [{ lidnr: 1 }, { lidnr: 2 }],
                    meta: {
                        page: 1,
                        itemsPerPage: 2,
                        totalItems: 3,
                        totalPages: 2,
                    },
                });
            }

            return jsonResponse({
                status: 'success',
                data: [{ lidnr: 3 }],
                meta: {
                    page: 2,
                    itemsPerPage: 2,
                    totalItems: 3,
                    totalPages: 2,
                },
            });
        });
        const client = createRadixClient({
            token: 'secret-token',
            fetch: fake.fetch,
        });

        const members = [];

        for await (const member of client.members.iterate({ itemsPerPage: 2, page: 1 })) {
            members.push(member);
        }

        expect(members).toEqual([{ lidnr: 1 }, { lidnr: 2 }, { lidnr: 3 }]);
        expect(fake.requests).toHaveLength(2);
        expect(fake.requests[0]?.url.searchParams.get('itemsPerPage')).toBe('2');
        expect(fake.requests[0]?.url.searchParams.get('page')).toBe('1');
        expect(fake.requests[1]?.url.searchParams.get('itemsPerPage')).toBe('2');
        expect(fake.requests[1]?.url.searchParams.get('page')).toBe('2');
    });

    test('returns binary content and reports a plain text 503', async () => {
        const bytes = new Uint8Array([1, 2, 3, 4]);
        const successful = fakeFetch(() => new Response(bytes, {
            status: 200,
            headers: { 'Content-Type': 'image/webp' },
        }));
        const client = createRadixClient({
            token: 'secret-token',
            fetch: successful.fetch,
        });

        const image = await client.photos.image(7, 'w320');

        expect(image.contentType).toBe('image/webp');
        expect(Array.from(image.data)).toEqual([1, 2, 3, 4]);
        expect(successful.requests[0]?.headers.get('Accept')).toBe('image/webp');

        const pending = fakeFetch(() => new Response('Rendition is being generated.', {
            status: 503,
            headers: { 'Retry-After': '5' },
        }));
        const pendingClient = createRadixClient({
            token: 'secret-token',
            fetch: pending.fetch,
        });
        const error = await pendingClient.photos.image(7, 'w320').catch((caught: unknown) => caught);

        expect(error).toBeInstanceOf(RadixApiError);

        if (!(error instanceof RadixApiError)) {
            throw new Error('Expected RadixApiError.');
        }

        expect(error.status).toBe(503);
        expect(error.type).toBeNull();
        expect(error.exception).toBe('Rendition is being generated.');
        expect(error.retryAfter).toBe(5);
    });

    test('forwards the abort signal to fetch', async () => {
        const controller = new AbortController();
        const signals: (AbortSignal | null | undefined)[] = [];
        const fake = fakeFetch((request) => {
            signals.push(request.init.signal);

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
        });
        const client = createRadixClient({
            token: 'secret-token',
            fetch: fake.fetch,
        });

        await client.activities.list({}, { signal: controller.signal });

        expect(signals[0]).toBe(controller.signal);
    });

    test('rejects a malformed collection envelope', async () => {
        const fake = fakeFetch(() => jsonResponse({
            status: 'success',
            data: [],
        }));
        const client = createRadixClient({
            token: 'secret-token',
            fetch: fake.fetch,
        });

        await expect(client.activities.list()).rejects.toThrow(
            'has no paginated envelope',
        );
    });
});
