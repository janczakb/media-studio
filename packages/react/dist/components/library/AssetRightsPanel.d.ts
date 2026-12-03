import type { StudioTransport } from '../../contracts';
export declare function AssetRightsPanel({ workspace, entry, transport, portal, onSaved }: {
    workspace: string;
    entry: string;
    transport: StudioTransport;
    portal: HTMLElement;
    onSaved: (revision: number) => void;
}): import("react/jsx-runtime").JSX.Element;
