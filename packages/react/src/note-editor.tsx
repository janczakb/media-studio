import {createRoot,type Root} from 'react-dom/client';
import {SimpleEditor} from './vendor/tiptap/components/tiptap-templates/simple/simple-editor';
import {NoteEditorLocalization} from './components/notes/editor-localization';
import {noteEditorMessages,type NoteEditorMessages} from './components/notes/editor-messages';
import type {Editor,JSONContent} from '@tiptap/core';

type Localization = {locale:string;direction:'rtl'|'ltr';messages:NoteEditorMessages};
let editor:Editor|null=null;
let root:Root|null=null;
let channel='';
let initialized=false;
let initialContent:JSONContent;
let editable=true;
const onReady=(value:Editor)=>{
  editor=value;
  window.parent.postMessage({type:'flex-note-ready',channel},window.parent.location.origin);
};
function render(localization?:Localization){
  if(localization){
    document.documentElement.lang=localization.locale;
    document.documentElement.dir=localization.direction;
  }
  root?.render(<NoteEditorLocalization.Provider value={localization?.messages??noteEditorMessages}>
    <SimpleEditor initialContent={initialContent} editable={editable} onReady={onReady}/>
  </NoteEditorLocalization.Provider>);
}
window.addEventListener('message',event=>{
  if(event.source!==window.parent||event.origin!==window.parent.location.origin)return;
  const message=event.data;
  if(!message||typeof message!=='object')return;
  if(message.type==='flex-note-init'&&!initialized&&typeof message.channel==='string'){
    initialized=true;
    channel=message.channel;
    initialContent=message.document;
    editable=message.editable!==false;
    document.documentElement.classList.toggle('dark',message.dark===true);
    document.body.style.backgroundColor=message.background;
    root=createRoot(document.getElementById('note-root')!);
    render(message.localization);
  }
  if(!channel||message.channel!==channel)return;
  if(message.type==='flex-note-locale')render(message.localization);
  if(message.type==='flex-note-background')document.body.style.backgroundColor=message.background;
  if(message.type==='flex-note-snapshot'&&editor)window.parent.postMessage({type:'flex-note-document',channel,request:message.request,document:editor.getJSON()},window.parent.location.origin);
});
window.parent.postMessage({type:'flex-note-load'},window.parent.location.origin);
window.addEventListener('pagehide',()=>editor?.destroy(),{once:true});
