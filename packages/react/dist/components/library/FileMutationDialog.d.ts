import type { Entry, StudioTransport } from '../../contracts';
import { type Messages } from '../../ui';
export declare function FileMutationDialog({ entry, operation, workspace, portal, transport, t, onClose, onSaved }: {
    entry: Entry;
    operation: 'duplicate' | 'replace';
    workspace: string;
    portal: HTMLDivElement;
    transport: StudioTransport;
    t: Messages;
    onClose: () => void;
    onSaved: (entry: Entry) => void;
}): import("react/jsx-runtime").JSX.Element;
