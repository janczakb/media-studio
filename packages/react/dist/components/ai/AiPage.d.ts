import type { AiConfiguration, StudioTransport } from '../../contracts';
export declare function AiPage({ info, error, onRetry, locale, portal, workspace, transport, initialSection }: {
    initialSection?: 'api' | 'connection';
    workspace: string | undefined;
    transport: StudioTransport;
    info: AiConfiguration | null;
    error: string;
    onRetry: () => void;
    locale: string;
    portal: HTMLDivElement;
}): import("react/jsx-runtime").JSX.Element;
