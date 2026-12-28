import type { RadixTransport } from '../transport.js';
import type { CallOptions } from '../types.js';

export interface ExamplesResource {
    notFound(options?: CallOptions): Promise<never>;
    serverError(options?: CallOptions): Promise<never>;
}

export function createExamplesResource(transport: RadixTransport): ExamplesResource {
    return {
        notFound: async (options) => {
            await transport.body<unknown>('/api/example404', options);
            throw new Error('The example 404 endpoint did not fail.');
        },
        serverError: async (options) => {
            await transport.body<unknown>('/api/example500', options);
            throw new Error('The example 500 endpoint did not fail.');
        },
    };
}
