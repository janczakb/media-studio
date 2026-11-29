export { Character } from './Character';
export type { CharacterProps } from './Character';
import { CharacterCreator as LocalizedCharacterCreator } from './CharacterCreator';
import { type CharacterMessages } from './messages';
export declare function CharacterCreator(props: Omit<Parameters<typeof LocalizedCharacterCreator>[0], 'messages'> & {
    messages?: CharacterMessages;
}): import("react").FunctionComponentElement<{
    value: import("./model").CharacterConfig;
    onChange: (value: import("./model").CharacterConfig) => void;
    onSave?: (value: import("./model").CharacterConfig) => void;
    label?: string;
    embedded?: boolean;
    footer?: import("react").ReactNode;
    messages: CharacterMessages;
}>;
export { createCharacterAudioDriver } from './audio';
export { defaultCharacter, normalizeCharacter, states, eyes, shapes } from './model';
export type { CharacterConfig, CharacterState } from './model';
