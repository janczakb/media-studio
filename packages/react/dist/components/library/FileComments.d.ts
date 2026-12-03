import type { CommentTransport } from '../../contracts';
import { type Messages } from '../../ui';
type FileCommentTransport = Pick<CommentTransport, 'list' | 'create'> & Partial<Pick<CommentTransport, 'mentions' | 'update'>>;
export declare function FileComments({ workspace, entry, transport, t, portal, controls }: {
    workspace: string;
    entry: string;
    transport: FileCommentTransport;
    t: Messages;
    portal: HTMLDivElement;
    controls: HTMLDivElement | null;
}): import("react/jsx-runtime").JSX.Element | null;
export {};
