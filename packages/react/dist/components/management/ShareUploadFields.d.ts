export declare const MAX_SHARE_UPLOAD_MIB = 1048576;
export declare function UploadSizeStepper({ value, onChange, disabled }: {
    value: number | null;
    onChange: (value: number | null) => void;
    disabled: boolean;
}): import("react/jsx-runtime").JSX.Element;
export declare function UploadExtensionsPicker({ extensions, categories, value, onChange, disabled, portal, unavailable }: {
    extensions: readonly string[];
    categories: Readonly<Record<string, string>> | undefined;
    value: string[];
    onChange: (value: string[]) => void;
    disabled: boolean;
    portal: HTMLElement;
    unavailable: boolean;
}): import("react/jsx-runtime").JSX.Element;
