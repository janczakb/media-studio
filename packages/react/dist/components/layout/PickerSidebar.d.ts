import type { Workspace } from '../../contracts';
import type { FolderSummary, FolderTreeClient } from '../../folders/FolderTreeClient';
import type { Messages } from '../../ui';
export declare function PickerWorkspaceSelect({ workspaces, active, onChange, portal, t }: {
    workspaces: Workspace[];
    active: string;
    onChange: (id: string) => void;
    portal: HTMLDivElement;
    t: Messages;
}): import("react/jsx-runtime").JSX.Element | null;
/** Picker navigation shares the bounded tree, without management/trash destinations. */
export declare function PickerSidebar({ client, path, collapsed, selected, preferenceKey, onRoot, onFolder, workspaceSelector, t }: {
    client: FolderTreeClient | null;
    path: readonly FolderSummary[];
    collapsed: boolean;
    selected: string | null;
    preferenceKey: string;
    onRoot: () => void;
    onFolder: (folder: FolderSummary) => void;
    workspaceSelector?: React.ReactNode;
    t: Messages;
}): import("react/jsx-runtime").JSX.Element;
