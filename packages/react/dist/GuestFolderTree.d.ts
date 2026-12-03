import { type FolderSummary } from './folders/FolderTreeClient';
interface GuestFolderOptions {
    collectionUrl: string;
    foldersUrl: string;
    stylesheetUrl: string;
    locale: string;
    scope: string;
    selected: string | null;
    path: FolderSummary[];
    collectionLabel: string;
}
export declare function mountGuestFolderTree(host: HTMLElement, options: GuestFolderOptions): Promise<void>;
export {};
