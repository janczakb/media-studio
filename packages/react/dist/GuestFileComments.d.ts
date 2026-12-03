interface GuestCommentOptions {
    endpoint: string;
    csrfToken: string;
    locale: string;
    author: string;
    error: string;
    stylesheetUrl: string;
    signal: AbortSignal;
}
export declare function mountGuestFileComments(host: HTMLElement, options: GuestCommentOptions): Promise<void>;
export {};
