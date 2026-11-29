import type { CharacterMessages } from './messages';
import { type ReactNode } from 'react';
import { type CharacterConfig } from './model';
type Props = {
    value: CharacterConfig;
    onChange: (value: CharacterConfig) => void;
    onSave?: (value: CharacterConfig) => void;
    label?: string;
    embedded?: boolean;
    footer?: ReactNode;
    messages: CharacterMessages;
};
export declare function CharacterCreator({ value, onChange, onSave, label, embedded, footer, messages: t }: Props): import("react/jsx-runtime").JSX.Element;
export {};
