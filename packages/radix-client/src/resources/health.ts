import type {
    GetHealthAtRootStatus200,
    GetHealthStatus200,
} from '../generated/api.js';
import type { RadixTransport } from '../transport.js';
import type { CallOptions } from '../types.js';

export interface HealthResource {
    get(options?: CallOptions): Promise<GetHealthStatus200>;
    legacy(options?: CallOptions): Promise<GetHealthAtRootStatus200>;
}

export function createHealthResource(transport: RadixTransport): HealthResource {
    return {
        get: (options) => transport.body<GetHealthStatus200>('/api/health', options),
        legacy: (options) => transport.body<GetHealthAtRootStatus200>('/api', options),
    };
}
