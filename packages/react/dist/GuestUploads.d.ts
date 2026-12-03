interface GuestUploadOptions {
    baseUrl: string;
    csrfToken: string;
    accept: string;
    allowFolders: boolean;
    currentParent: () => string | null;
    locale: string;
    stylesheetUrl: string;
    trigger: HTMLElement;
    onComplete: () => void;
}
export declare function mountGuestUploads(host: HTMLElement, options: GuestUploadOptions): Promise<void>;
export { mountGuestFolderTree } from "./GuestFolderTree";
export { mountGuestFileComments } from "./GuestFileComments";
export { mountGuestPreviewMenu } from "./GuestPreviewMenu";
