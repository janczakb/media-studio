import type { ManagementTransport, StudioTag } from '../../management-contracts';
export declare function TagsPage({ workspace, transport, onOpenTag }: {
    workspace: string;
    transport: ManagementTransport;
    onOpenTag: (tag: StudioTag) => void;
}): import("react/jsx-runtime").JSX.Element;
