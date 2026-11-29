import {useStudioLocalization} from '../../workspace-i18n';
import {Button,isRTL,ColorSwatchPicker,Input,Label,Modal,Spinner,TextField} from '@heroui/react';
import {useEffect,useMemo,useRef,useState} from 'react';
import type {StudioTransport,Entry,NotePayload} from '../../contracts';
import {randomId} from '../../random-id';
import type {NoteEditorMessages} from './editor-messages';

export function NoteComposer({workspace,parent,entry,transport,portal,editable=true,onClose,onSaved}:{workspace:string;parent:string|null;entry:Entry|null;transport:StudioTransport;portal:HTMLElement;editable?:boolean;onClose:()=>void;onSaved:(entry:Entry)=>void}){
  const {locale,messages:t}=useStudioLocalization();
  const localization=useMemo(()=>({
    locale,
    direction:isRTL(locale)?'rtl':'ltr',
    messages:Object.fromEntries((Object.keys(t).filter(key=>key.startsWith('noteEditor')) as (keyof NoteEditorMessages)[]).map(key=>[key,t[key]])) as NoteEditorMessages,
  }),[locale,t]);
 const [title,setTitle]=useState(entry?.name??''),[background,setBackground]=useState('#ffffff'),[initial,setInitial]=useState<NotePayload|null>(null),[ready,setReady]=useState(false),[busy,setBusy]=useState(false),[error,setError]=useState('');
 const frame=useRef<HTMLIFrameElement>(null),channel=useRef(randomId()),key=useRef(randomId()),request=useRef<AbortController|null>(null);
 const pending=useRef<{resolve:(doc:Record<string,unknown>)=>void;reject:(error:Error)=>void;id:string;timer:ReturnType<typeof setTimeout>}|null>(null);
 const html=`<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="${new URL('./note-editor.css',import.meta.url).href}"></head><body><div id="note-root"></div><script type="module" src="${new URL('./note-editor.js',import.meta.url).href}"></script></body></html>`;
 useEffect(()=>{const controller=new AbortController();if(entry){void transport.note!(workspace,entry.id,controller.signal).then(note=>{if(!controller.signal.aborted){setInitial(note);setBackground(note.background);}}).catch(reason=>{if(!controller.signal.aborted)setError(String(reason));});}else setInitial({entry:null,background:'#ffffff',document:{type:'doc',content:[{type:'paragraph'}]}});return()=>{controller.abort();request.current?.abort();if(pending.current){clearTimeout(pending.current.timer);pending.current.reject(new Error('Closed'));}};},[workspace,entry?.id,transport]);
 useEffect(()=>{const receive=(event:MessageEvent)=>{
  if(event.source!==frame.current?.contentWindow||event.origin!==location.origin&&event.origin!=='null')return;
  const message=event.data;
  if(message?.type==='flex-note-load'&&initial)frame.current?.contentWindow?.postMessage({type:'flex-note-init',channel:channel.current,document:initial.document,background:initial.background,dark:portal.classList.contains('dark'),editable,localization},location.origin);
  if(message?.channel!==channel.current)return;
  if(message.type==='flex-note-ready')setReady(true);
  if(message.type==='flex-note-document'&&pending.current&&pending.current.id===message.request){clearTimeout(pending.current.timer);pending.current.resolve(message.document);pending.current=null;}
 };window.addEventListener('message',receive);return()=>window.removeEventListener('message',receive);},[initial,portal,editable,localization]);
 useEffect(()=>{
  if(ready)frame.current?.contentWindow?.postMessage({type:'flex-note-locale',channel:channel.current,localization},location.origin);
 },[ready,localization]);
 const save=async()=>{if(busy||!ready||!title.trim())return;setBusy(true);setError('');const controller=new AbortController();request.current=controller;try{
  const document=await new Promise<Record<string,unknown>>((resolve,reject)=>{const id=randomId();pending.current={resolve,reject,id,timer:setTimeout(()=>{pending.current=null;reject(new Error(t.noteEditorTimeout));},5000)};frame.current?.contentWindow?.postMessage({type:'flex-note-snapshot',channel:channel.current,request:id},location.origin);});
  const note=entry?await transport.updateNote!(workspace,entry.id,{title:title.trim(),background,document,revision:entry.revision},controller.signal):await transport.createNote!(workspace,{title:title.trim(),background,document,parent,key:key.current},controller.signal);
  if(!controller.signal.aborted&&note.entry)onSaved(note.entry);
 }catch(reason){if(!controller.signal.aborted)setError(reason instanceof Error?reason.message:'Error');}finally{if(!controller.signal.aborted)setBusy(false);}};
 return <Modal><Modal.Backdrop isOpen isDismissable={!busy} isKeyboardDismissDisabled={busy} onOpenChange={open=>{if(!open&&!busy)onClose();}} UNSTABLE_portalContainer={portal}><Modal.Container size="lg" placement="center"><Modal.Dialog className="fms-note-dialog"><Modal.CloseTrigger isDisabled={busy}/><Modal.Header><Modal.Heading>{t.noteNote}</Modal.Heading></Modal.Header><Modal.Body><TextField value={title} onChange={setTitle} isDisabled={busy||!editable}><Label>{t.noteTitle}</Label><Input variant="secondary" maxLength={191} placeholder={t.noteNoteTitle}/></TextField><ColorSwatchPicker variant="circle" aria-label={t.noteBackgroundColor} value={background} onChange={color=>{const value=color.toString('hex');setBackground(value);frame.current?.contentWindow?.postMessage({type:'flex-note-background',channel:channel.current,background:value},location.origin);}} size="sm">{['#ffffff','#fef3c7','#dbeafe','#dcfce7','#fce7f3','#ede9fe'].map(color=><ColorSwatchPicker.Item key={color} color={color} isDisabled={busy||!editable}><ColorSwatchPicker.Swatch/><ColorSwatchPicker.Indicator/></ColorSwatchPicker.Item>)}</ColorSwatchPicker>{!ready&&!error&&<Spinner size="sm"/>}{initial&&<iframe className="fms-note-editor" title={t.noteNoteEditor} ref={frame} srcDoc={html}/>}{error&&<p role="alert" className="fms-error">{error}</p>}</Modal.Body>{editable&&<Modal.Footer><Button isDisabled={!ready||busy||!title.trim()} onPress={()=>void save()}>{busy&&<Spinner size="sm"/>}{t.noteSaveNote}</Button></Modal.Footer>}</Modal.Dialog></Modal.Container></Modal.Backdrop></Modal>;
}
