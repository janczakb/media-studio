import {createRoot} from 'react-dom/client';
import {useEffect,useState} from 'react';
import {loadStudioLocale,resolveStudioLocale} from '../workspace-i18n';
import {CharacterCreator} from './CharacterCreator';
import {characterMessages,type CharacterMessages} from './messages';
import {defaultCharacter,normalizeCharacter} from './model';
function Demo(){
 const [value,setValue]=useState(()=>{try{return normalizeCharacter(JSON.parse(localStorage.getItem('flex-character-v1')??'null'));}catch{return defaultCharacter;}});
 const [messages,setMessages]=useState<CharacterMessages>();
 useEffect(()=>{
  let active=true;
  void loadStudioLocale(resolveStudioLocale(document.documentElement.lang,...navigator.languages)).then(value=>{if(active)setMessages(value.messages);},()=>{if(active)setMessages(characterMessages);});
  return ()=>{active=false;};
 },[]);
 if(!messages)return null;
 return <CharacterCreator messages={messages} value={value} onChange={setValue} onSave={c=>localStorage.setItem('flex-character-v1',JSON.stringify(c))}/>;
}
const element=document.getElementById('characters');if(element)createRoot(element).render(<Demo/>);
