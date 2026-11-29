import type { StudioTransport, Workspace } from '../../contracts';
export declare function WorkspaceMenu({ workspace, transport, portal, onSaved }: {
    workspace: Workspace;
    transport: StudioTransport;
    portal: HTMLElement;
    onSaved: (workspace: Workspace) => void;
}): import("react/jsx-runtime").JSX.Element | null;
