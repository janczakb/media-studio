import type { AdministrationTransport } from '../../management-contracts';
export declare function AdministrationBatches({ transport, portal, close, initialWorkspace }: {
    transport: AdministrationTransport;
    portal: HTMLElement;
    close: () => void;
    initialWorkspace: string;
}): import("react/jsx-runtime").JSX.Element;
