import type { TransferTransport } from './types';
export declare class TransferHttpError extends Error {
    readonly status: number;
    readonly retryAfterMs?: number | undefined;
    constructor(status: number, message: string, retryAfterMs?: number | undefined);
}
export declare function createUploadTransport(options: {
    baseUrl: string;
    scope?: 'workspace' | 'share';
    csrfToken?: () => string;
    credentials?: RequestCredentials;
}): TransferTransport;
