import { type StudioLocalization } from './workspace-i18n';
export interface StudioAuthOptions {
    screen: string;
    token?: string;
    email?: string;
    prefix: string;
    home: string;
    registration: boolean;
    primaryColor: string;
    stylesheetUrl: string;
    locale?: string;
    localization?: StudioLocalization;
}
export declare function mountStudioAuth(host: HTMLElement, options: StudioAuthOptions): {
    destroy(): void;
};
