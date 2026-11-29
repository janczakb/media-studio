export {Character} from './Character';
export type {CharacterProps} from './Character';
import {createElement} from 'react';
import {CharacterCreator as LocalizedCharacterCreator} from './CharacterCreator';
import {characterMessages,type CharacterMessages} from './messages';

export function CharacterCreator(props: Omit<Parameters<typeof LocalizedCharacterCreator>[0], 'messages'> & {messages?: CharacterMessages}) {
  return createElement(LocalizedCharacterCreator, {...props, messages: props.messages ?? characterMessages});
}
export {createCharacterAudioDriver} from './audio';
export {defaultCharacter,normalizeCharacter,states,eyes,shapes} from './model';
export type {CharacterConfig,CharacterState} from './model';
