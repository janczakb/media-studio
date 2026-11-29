import {createContext,useContext} from 'react';
import {noteEditorMessages} from './editor-messages';

export const NoteEditorLocalization = createContext(noteEditorMessages);

export function useNoteEditorMessages() {
    return useContext(NoteEditorLocalization);
}
