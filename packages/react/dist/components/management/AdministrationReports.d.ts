import { type ComponentProps, type ReactNode } from 'react';
import type { AdministrationReports, AdministrationTransport } from '../../management-contracts';
import { ManagementSelect } from './shared';
import type { AdministrationLocation } from './administration-location';
export declare function AdministrationDetails({ portal, title, close, children }: {
    portal: HTMLElement;
    title: string;
    close: () => void;
    children: ReactNode;
}): import("react/jsx-runtime").JSX.Element;
type Props = {
    transport: AdministrationTransport;
    locale: string;
    portal: HTMLElement;
};
export declare function AdministrationTable({ label, caption, compact, children }: {
    label: string;
    caption?: string;
    compact?: boolean;
    children: ReactNode;
}): import("react/jsx-runtime").JSX.Element;
export declare function AdministrationFilter(props: ComponentProps<typeof ManagementSelect>): import("react/jsx-runtime").JSX.Element;
export declare function AdministrationReport<K extends keyof AdministrationReports>({ report, transport, locale, storagePermission }: Props & {
    report: K;
    storagePermission?: boolean;
}): import("react/jsx-runtime").JSX.Element;
export declare function AdministrationSecurity({ transport, portal, locale, canRevoke, locationState }: Props & {
    canRevoke: boolean;
    locationState: AdministrationLocation;
}): import("react/jsx-runtime").JSX.Element;
export declare function AdministrationAiUsageView({ transport, portal, locale, locationState }: Props & {
    locationState: AdministrationLocation;
}): import("react/jsx-runtime").JSX.Element;
export {};
