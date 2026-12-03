interface PreviewMenuOptions {
    stylesheetUrl: string;
    label: string;
    openLabel: string;
    downloadLabel: string;
    preview: HTMLAnchorElement;
    download: HTMLAnchorElement;
    fallback: HTMLElement;
    signal: AbortSignal;
}
export declare function mountGuestPreviewMenu(host: HTMLDivElement, options: PreviewMenuOptions): Promise<void>;
export {};
