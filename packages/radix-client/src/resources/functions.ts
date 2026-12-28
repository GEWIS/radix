import type {
    GetBodyFunctionsStatus200,
    GetBoardFunctionsStatus200,
} from '../generated/api.js';
import type { RadixTransport } from '../transport.js';
import type { CallOptions, DataOf } from '../types.js';

export interface FunctionsResource {
    board(options?: CallOptions): Promise<DataOf<GetBoardFunctionsStatus200>>;
    body(options?: CallOptions): Promise<DataOf<GetBodyFunctionsStatus200>>;
}

export function createFunctionsResource(transport: RadixTransport): FunctionsResource {
    return {
        board: (options) => transport.single<GetBoardFunctionsStatus200>('/api/boardFunctions', options),
        body: (options) => transport.single<GetBodyFunctionsStatus200>('/api/bodyFunctions', options),
    };
}
