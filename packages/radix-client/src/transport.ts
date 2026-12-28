import { RadixApiError } from './errors.js';
import { isPaginationMeta, isRecord } from './guards.js';
import type {
    BinaryResponse,
    CallOptions,
    CollectionItem,
    DataOf,
    Page,
} from './types.js';

const DEFAULT_BASE_URL = 'https://gewis.nl';

export interface TransportOptions {
    token: string;
    baseUrl?: string;
    apiVersion: string;
    fetch?: typeof globalThis.fetch;
}

interface RequestOptions {
    query?: Record<string, unknown>;
    signal?: AbortSignal;
    accept?: string;
}

function queryRecord(query: object | undefined): Record<string, unknown> {
    const record: Record<string, unknown> = {};

    if (undefined === query) {
        return record;
    }

    for (const [key, value] of Object.entries(query)) {
        record[key] = value;
    }

    return record;
}

function parseRetryAfter(value: string | null): number | null {
    if (null === value || '' === value.trim()) {
        return null;
    }

    const seconds = Number(value);

    if (Number.isFinite(seconds) && seconds >= 0) {
        return seconds;
    }

    const date = Date.parse(value);

    if (Number.isNaN(date)) {
        return null;
    }

    return Math.max(
        0,
        Math.ceil((date - Date.now()) / 1000),
    );
}

function errorFromResponse(
    response: Response,
    bodyText: string,
): RadixApiError {
    let type: string | null = null;
    let exception: string | null = bodyText || null;

    if ('' !== bodyText) {
        try {
            const parsed: unknown = JSON.parse(bodyText);

            if (isRecord(parsed) && isRecord(parsed.error)) {
                if ('string' === typeof parsed.error.type) {
                    type = parsed.error.type;
                }

                if ('string' === typeof parsed.error.exception) {
                    exception = parsed.error.exception;
                } else if (null === parsed.error.exception) {
                    exception = null;
                }
            }
        } catch {
            // A binary or plain-text error has no JSON envelope; keep its text as the exception.
        }
    }

    return new RadixApiError(
        response.status,
        type,
        exception,
        parseRetryAfter(response.headers.get('Retry-After')),
    );
}

function unwrapData<Data>(body: unknown, path: string): Data {
    if (!isRecord(body) || !('data' in body)) {
        throw new Error(`The response for ${path} has no data envelope.`);
    }

    return body.data as Data;
}

function unwrapCollection<Item>(
    body: unknown,
    path: string,
): Page<Item> {
    if (
        !isRecord(body)
        || !Array.isArray(body.data)
        || !isPaginationMeta(body.meta)
    ) {
        throw new Error(`The collection response for ${path} has no paginated envelope.`);
    }

    return {
        data: body.data as Item[],
        meta: body.meta,
    };
}

export class RadixTransport {
    private readonly baseUrl: string;
    private readonly fetchImpl: typeof globalThis.fetch;

    public constructor(
        private readonly options: TransportOptions,
    ) {
        this.baseUrl = (options.baseUrl ?? DEFAULT_BASE_URL).replace(/\/+$/, '');
        this.fetchImpl = options.fetch ?? globalThis.fetch;

        if ('function' !== typeof this.fetchImpl) {
            throw new TypeError('A fetch implementation is required.');
        }
    }

    public async single<Response>(
        path: string,
        options: RequestOptions = {},
    ): Promise<DataOf<Response>> {
        const body = await this.json(path, options);

        if (null === body) {
            throw new Error(`The response for ${path} was unexpectedly empty.`);
        }

        return unwrapData<DataOf<Response>>(body, path);
    }

    public async optionalSingle<Response>(
        path: string,
        options: RequestOptions = {},
    ): Promise<DataOf<Response> | null> {
        const body = await this.json(path, options);

        if (null === body) {
            return null;
        }

        return unwrapData<DataOf<Response>>(body, path);
    }

    public collection<Response>(
        path: string,
        query?: object,
        options: CallOptions = {},
    ): Promise<Page<CollectionItem<Response>>> {
        return this.collectionAt<CollectionItem<Response>>(
            path,
            queryRecord(query),
            options,
        );
    }

    public async *iterate<Response>(
        path: string,
        query?: object,
        options: CallOptions = {},
    ): AsyncGenerator<CollectionItem<Response>, void, void> {
        const initial = queryRecord(query);
        let page = 'number' === typeof initial.page ? initial.page : 1;

        while (true) {
            const current = await this.collectionAt<CollectionItem<Response>>(
                path,
                {
                    ...initial,
                    page,
                },
                options,
            );

            for (const item of current.data) {
                yield item;
            }

            if (page >= current.meta.totalPages || 0 === current.data.length) {
                return;
            }

            ++page;
        }
    }

    public async body<Body>(
        path: string,
        options: RequestOptions = {},
    ): Promise<Body> {
        const body = await this.json(path, options);

        if (!isRecord(body)) {
            throw new Error(`The response for ${path} is not a JSON object.`);
        }

        return body as Body;
    }

    public async binary(
        path: string,
        options: CallOptions = {},
    ): Promise<BinaryResponse> {
        const response = await this.request(path, {
            accept: 'image/webp',
            signal: options.signal,
        });

        if (!response.ok) {
            throw errorFromResponse(
                response,
                await response.text(),
            );
        }

        return {
            data: new Uint8Array(await response.arrayBuffer()),
            contentType: response.headers.get('Content-Type') ?? 'application/octet-stream',
        };
    }

    private async collectionAt<Item>(
        path: string,
        query: Record<string, unknown>,
        options: CallOptions = {},
    ): Promise<Page<Item>> {
        const body = await this.json(path, {
            query,
            signal: options.signal,
        });

        return unwrapCollection<Item>(body, path);
    }

    private async json(
        path: string,
        options: RequestOptions = {},
    ): Promise<unknown> {
        const response = await this.request(path, options);

        if (!response.ok) {
            throw errorFromResponse(
                response,
                await response.text(),
            );
        }

        if (204 === response.status) {
            return null;
        }

        const parsed: unknown = await response.json();

        return parsed;
    }

    private async request(
        path: string,
        options: RequestOptions = {},
    ): Promise<Response> {
        const url = new URL(this.baseUrl + path);

        for (
            const [key, value] of Object.entries(options.query ?? {})
        ) {
            if (undefined === value || null === value) {
                continue;
            }

            if (Array.isArray(value)) {
                for (const item of value) {
                    url.searchParams.append(key, String(item));
                }

                continue;
            }

            url.searchParams.set(key, String(value));
        }

        const headers = new Headers({
            Accept: options.accept ?? 'application/json',
            Authorization: `Bearer ${this.options.token}`,
            'X-Api-Version': this.options.apiVersion,
        });

        return await this.fetchImpl(url, {
            method: 'GET',
            headers,
            signal: options.signal,
        });
    }
}
