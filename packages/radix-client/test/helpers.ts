export interface RecordedRequest {
    url: URL;
    init: RequestInit;
    headers: Headers;
}

export type Responder = (
    request: RecordedRequest,
) => Response | Promise<Response>;

export interface FakeFetch {
    fetch: typeof globalThis.fetch;
    requests: RecordedRequest[];
}

export function fakeFetch(responder: Responder): FakeFetch {
    const requests: RecordedRequest[] = [];

    const fetchImpl = async (
        input: RequestInfo | URL,
        init?: RequestInit,
    ): Promise<Response> => {
        let url: URL;

        if (input instanceof URL) {
            url = input;
        } else if ('string' === typeof input) {
            url = new URL(input);
        } else {
            url = new URL(input.url);
        }

        const headers = new Headers(init?.headers);
        const request: RecordedRequest = {
            url,
            init: init ?? {},
            headers,
        };

        requests.push(request);

        return await responder(request);
    };

    return {
        fetch: fetchImpl as typeof globalThis.fetch,
        requests,
    };
}

export function jsonResponse(
    body: unknown,
    status = 200,
    headers: Record<string, string> = {},
): Response {
    return new Response(JSON.stringify(body), {
        status,
        headers: {
            'Content-Type': 'application/json; charset=utf-8',
            ...headers,
        },
    });
}

export function errorResponse(
    status: number,
    type: string | null,
    exception: string | null,
    headers: Record<string, string> = {},
): Response {
    return jsonResponse({
        status: 403 === status ? 'forbidden' : 404 === status ? 'notfound' : 'error',
        error: {
            type,
            exception,
        },
    }, status, headers);
}
