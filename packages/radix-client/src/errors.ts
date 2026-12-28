export class RadixApiError extends Error {
    public readonly status: number;
    public readonly type: string | null;
    public readonly exception: string | null;
    public readonly retryAfter: number | null;

    public constructor(
        status: number,
        type: string | null,
        exception: string | null,
        retryAfter: number | null,
    ) {
        super(exception ?? (type ? `HTTP ${status}: ${type}` : `HTTP ${status}`));
        this.name = 'RadixApiError';
        this.status = status;
        this.type = type;
        this.exception = exception;
        this.retryAfter = retryAfter;
    }
}
