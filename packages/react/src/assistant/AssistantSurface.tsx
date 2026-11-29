import {useStudioLocalization} from '../workspace-i18n';
import {useAssistantPreview} from './AssistantBoundary';
import {VirtualAssistantHistory} from './VirtualAssistantHistory';
import {VirtualAssistantMessages} from './VirtualAssistantMessages';
import {usePopoverDismiss} from '../usePopoverDismiss';
import {useDictation} from './useDictation';
import {DictationWaveform} from './DictationWaveform';
import type {AssistantAction} from './contracts';
import {Button,Dropdown,Input,Label,ListBox,Modal,Select,Spinner,TextArea} from '@heroui/react';
import {Mic01Icon,ExpandIcon,CollapseIcon,Cancel01Icon,Add01Icon,ArrowUp02Icon,HistoryIcon,StopIcon,Edit02Icon,ArrowRight01Icon,ArrowDown01Icon,Search01Icon,ArrowLeft01Icon,Copy01Icon,CheckmarkCircle01Icon,MoreHorizontalIcon,Delete02Icon,BubbleChatIcon,UserIcon,File01Icon,Folder01Icon} from '@hugeicons/core-free-icons';
import {useCallback,useEffect,useLayoutEffect,useRef,useState,type CSSProperties} from 'react';
import {AnimatePresence,motion,useReducedMotion} from 'motion/react';
import {createPortal} from 'react-dom';
import {Character} from '../characters/Character';
import {defaultCharacter,normalizeCharacter} from '../characters/model';
import {CharacterCreator} from '../characters/CharacterCreator';
import {Icon,errorText} from '../ui';
import {AssistantMarkdown} from './AssistantMarkdown';
import {useStreamingText} from './useStreamingText';
import {randomId} from '../random-id';
import type {AssistantConfiguration,AssistantConversation,AssistantThread,AssistantTransport,AssistantProfile,AssistantAttachment} from './contracts';

interface Props {open:boolean;onOpen:()=>void;historyOpen:boolean;onHistoryChange:(value:boolean)=>void;onClose:()=>void;host:HTMLDivElement;target:HTMLDivElement;preview:boolean;workspace:string;file:string|null;folder:string|null;transport:AssistantTransport;configuration:AssistantConfiguration;locale:string;identity:string;onMutation:()=>void;onAction:(action:AssistantAction)=>void;userName:string}
const active=(thread:AssistantThread|null)=>thread?.run?.state==='queued'||thread?.run?.state==='running';
export default function AssistantSurface({open,onOpen,historyOpen,onHistoryChange:setHistoryOpen,onClose,host,target,preview,workspace,file,folder,transport,configuration,locale,identity,onMutation,onAction,userName}:Props){
  const {messages:t}=useStudioLocalization();
  const reduce=useReducedMotion();
  const actionHandler=useRef(onAction);actionHandler.current=onAction;
  const [renameChat,setRenameChat]=useState<AssistantConversation|null>(null),[renameTitle,setRenameTitle]=useState(''),[historyBusy,setHistoryBusy]=useState(false),[deletedChat,setDeletedChat]=useState<AssistantConversation|null>(null);
  const historyMutation=useRef<AbortController|null>(null);
  useEffect(()=>()=>historyMutation.current?.abort(),[]);
  async function manageChat(action:'rename'|'remove'|'restore',item:AssistantConversation){if(historyBusy)return;const method=transport[action];if(!method)return;const controller=new AbortController();historyMutation.current=controller;setHistoryBusy(true);setError('');try{const value=action==='rename'?await transport.rename!(workspace,item.id,renameTitle.trim(),item.revision??1,controller.signal):action==='remove'?await transport.remove!(workspace,item.id,item.revision??1,controller.signal):await transport.restore!(workspace,item.id,item.revision??1,controller.signal);if(controller.signal.aborted)return;if(action==='remove'){setHistoryOverrides(list=>historyOverride(list,item.id,null));setDeletedChat(value);if(selected===item.id){setSelected(null);setThread(null);setDraft('');setPendingFinish(null);onClose();}}else if(action==='restore'){setDeletedChat(null);setHistoryOverrides(list=>historyOverride(list,item.id,value));}else{setHistoryOverrides(list=>historyOverride(list,item.id,value));if(selected===item.id)setThread(current=>current?{...current,title:value.title}:current);setRenameChat(null);}}catch(e){if(!controller.signal.aborted){setError(errorText(e));}}finally{if(!controller.signal.aborted)setHistoryBusy(false);}}
  const [attachments,setAttachments]=useState<AssistantAttachment[]>([]),[uploading,setUploading]=useState(false),[copied,setCopied]=useState<string|null>(null);
  const fileInput=useRef<HTMLInputElement>(null),textarea=useRef<HTMLTextAreaElement>(null),uploadRequest=useRef<AbortController|null>(null);
  useEffect(()=>()=>uploadRequest.current?.abort(),[]);

  async function uploadFiles(files:FileList|null){if(!files?.length||!transport.upload||uploading)return;if(attachments.length+files.length>5){setError(t.assistantAttachmentCountLimit);return;}const controller=new AbortController();uploadRequest.current=controller;setUploading(true);setError('');try{for(const file of Array.from(files)){if(file.size>8388608)throw new Error(t.assistantAttachmentSizeLimit);const item=await transport.upload(workspace,file,controller.signal);if(!controller.signal.aborted)setAttachments(previous=>[...previous,item]);}}catch(e){if(!controller.signal.aborted)setError(errorText(e));}finally{if(!controller.signal.aborted)setUploading(false);if(fileInput.current)fileInput.current.value='';}}
  const applyAction=(prompt:string)=>{setText(prompt);requestAnimationFrame(()=>textarea.current?.focus());};
  const storageKey='fms.assistant.'+encodeURIComponent(identity)+'.'+workspace;
  const [modelOpen,setModelOpen]=useState(false),[actionsOpen,setActionsOpen]=useState(false),[profileOpen,setProfileOpen]=useState(false);
  const closeModel=useCallback(()=>setModelOpen(false),[]),closeActions=useCallback(()=>setActionsOpen(false),[]);
  usePopoverDismiss(target,modelOpen,closeModel,storageKey+'.model');
  usePopoverDismiss(target,actionsOpen,closeActions,storageKey+'.actions');
  const closeProfile=useCallback(()=>setProfileOpen(false),[]);
  usePopoverDismiss(target,profileOpen,closeProfile,storageKey+'.profile');
  const [selected,setSelected]=useState<string|null>(()=>{try{return sessionStorage.getItem(storageKey);}catch{return null;}});
  const [thread,setThread]=useState<AssistantThread|null>(null),[historyOverrides,setHistoryOverrides]=useState<Record<string,AssistantConversation|null>>({}),[historyQuery,setHistoryQuery]=useState(''),[historySearch,setHistorySearch]=useState('');
  const [text,setText]=useState(''),[model,setModel]=useState(configuration.models[0]?.id??''),[contextOn,setContextOn]=useState(true),[draft,setDraft]=useState(''),[error,setError]=useState(''),[busy,setBusy]=useState(false),[loading,setLoading]=useState(false),[attempt,setAttempt]=useState(0);
  const dictation=useDictation(locale,setText,setError);
  useLayoutEffect(()=>{const field=textarea.current;if(field){field.style.height='auto';field.style.height=Math.min(160,Math.max(30,field.scrollHeight))+'px';}},[text,dictation.interim]);
  const dictating=dictation.state!=='idle';
  useEffect(()=>{if(!open)dictation.cancel();},[open]);
  const visibleDraft=useStreamingText(draft);
  const [pendingFinish,setPendingFinish]=useState<AssistantThread|null>(null);
  useEffect(()=>{if(pendingFinish&&visibleDraft===draft){setThread(current=>mergeLatest(current,pendingFinish));setPendingFinish(null);setDraft('');if(pendingFinish.run?.error)setError(pendingFinish.run.error);}},[visibleDraft,draft,pendingFinish]);
  const [width,setWidth]=useState(()=>{try{return Math.max(320,Math.min(800,Number(localStorage.getItem(storageKey+'.width'))||384));}catch{return 384;}}),[full,setFull]=useState(false);
  const {profile,setProfile,setPanelWidth}=useAssistantPreview();
  const [editingProfile,setEditingProfile]=useState<AssistantProfile|null>(null),[savingProfile,setSavingProfile]=useState(false),[profileError,setProfileError]=useState(''),[nameDraft,setNameDraft]=useState<string|null>(null);
  const [appearanceDialog,setAppearanceDialog]=useState<HTMLDivElement|null>(null);
  const profileRequest=useRef<AbortController|null>(null);
  useEffect(()=>()=>profileRequest.current?.abort(),[]);
  async function saveProfile(nameOnly=false) {
    if(!editingProfile||!transport.saveProfile||profileRequest.current)return;
    const next=nameOnly?{...profile,name:nameDraft?.trim()??''}:editingProfile;
    if(!next.name.trim())return;
    const controller=new AbortController();
    profileRequest.current=controller;
    setSavingProfile(true);
    setProfileError('');
    try {
      const value=await transport.saveProfile(workspace,next,controller.signal);
      if(controller.signal.aborted)return;
      setProfile({...value,character:normalizeCharacter(value.character)});
      if(nameOnly){
        setEditingProfile(current=>current&&{...current,name:value.name,revision:value.revision});
        setNameDraft(null);
      }else setEditingProfile(null);
    } catch(e) {
      if(!controller.signal.aborted)setProfileError(errorText(e));
    } finally {
      profileRequest.current=null;
      if(!controller.signal.aborted)setSavingProfile(false);
    }
  }
  const character=profile.character??defaultCharacter;
  const persistWidth=()=>{try{localStorage.setItem(storageKey+'.width',String(width));}catch{}};
  const createdSelection=useRef<string|null>(null);
  const pendingRequest=useRef<{fingerprint:string;key:string}|null>(null),changedRun=useRef<string|null>(null);
  const panel=useRef<HTMLElement>(null),mutation=useRef<AbortController|null>(null),streamRequest=useRef<AbortController|null>(null),lock=useRef(false),alive=useRef(true);
  useEffect(()=>{alive.current=true;return()=>{alive.current=false;mutation.current?.abort();};},[]);
  useEffect(()=>{try{if(selected)sessionStorage.setItem(storageKey,selected);else sessionStorage.removeItem(storageKey);}catch{}},[selected,storageKey]);
  useEffect(()=>{if(selected&&createdSelection.current===selected){createdSelection.current=null;return;}const controller=new AbortController();if(lock.current)return;setThread(null);setDraft('');setError('');if(!selected){setLoading(false);return;}setLoading(true);
    void transport.show(workspace,selected,controller.signal).then(value=>{if(!controller.signal.aborted){setThread(value);setModel(configuration.models.some(m=>m.id===value.run?.model_key)?value.run!.model_key:configuration.models[0]?.id??'');}}).catch(e=>{if(!controller.signal.aborted)setError(errorText(e));}).finally(()=>{if(!controller.signal.aborted)setLoading(false);});return()=>controller.abort();
  },[selected,workspace,transport,attempt]);
  useEffect(()=>{const timer=setTimeout(()=>setHistoryQuery(historySearch.trim()),200);return()=>clearTimeout(timer);},[historySearch]);
  const [paging,setPaging]=useState(false),[pagingError,setPagingError]=useState(false);
  const pageRequest=useRef<AbortController|null>(null),pageLock=useRef(false);
  useEffect(()=>{pageRequest.current?.abort();pageLock.current=false;setPaging(false);setPagingError(false);return()=>pageRequest.current?.abort();},[selected]);
  async function loadMessages(direction:'older'|'newer'){
    const cursor=direction==='older'?thread?.nextCursor:thread?.newerCursor;
    if(pageLock.current||!selected||!cursor)return;
    const controller=new AbortController();pageRequest.current=controller;pageLock.current=true;setPaging(true);setPagingError(false);
    try{const page=await transport.show(workspace,selected,controller.signal,direction==='older'?{before:cursor}:{after:cursor});if(controller.signal.aborted)return;
      setThread(current=>{if(!current||current.id!==page.id)return current;const all=[...new Map([...current.messages,...page.messages].map(m=>[m.id,m])).values()].sort((a,b)=>a.id.localeCompare(b.id));const trimmed=all.length>180;const messages=direction==='older'?all.slice(0,180):all.slice(-180);
        return {...current,messages,nextCursor:direction==='older'?(page.nextCursor??null):trimmed?messages[0]!.id:current.nextCursor??null,newerCursor:direction==='newer'?(page.newerCursor??null):trimmed?messages.at(-1)!.id:current.newerCursor??null};});
    }catch(e){if(!controller.signal.aborted){setPagingError(true);setError(errorText(e));}}finally{if(pageRequest.current===controller){pageLock.current=false;setPaging(false);}}
  }
  useEffect(()=>{if(!historyOpen||renameChat)return;const outside=(event:Event)=>{const inside=event.composedPath().some(node=>node instanceof Element&&(node.closest('.fms-assistant-history-drawer,.fms-assistant-history-popover')||node.getAttribute('aria-label')==='AI chats'||node.getAttribute('aria-label')==='Rozmowy AI'));if(!inside)setHistoryOpen(false);};const root=target.getRootNode();root.addEventListener('pointerdown',outside,true);return()=>root.removeEventListener('pointerdown',outside,true);},[historyOpen,renameChat,target]);
  const runId=active(thread)?thread!.run!.id:null;
  useEffect(()=>{if(!selected||!runId)return;const controller=new AbortController();streamRequest.current=controller;let after=0,complete=false,pending='',frame=0;
    const paint=()=>{frame=0;if(pending){const chunk=pending;pending='';setDraft(v=>v+chunk);}};
    setDraft('');
    void(async()=>{let failures=0;
      while(!controller.signal.aborted&&!complete){try{
        await transport.events(workspace,selected,runId,after,event=>{after=event.id;if(event.type==='delta'){pending+=event.data.text??'';if(!frame)frame=requestAnimationFrame(paint);}if(event.type==='action'&&event.data.ok&&event.data.actionId)actionHandler.current(event.data as AssistantAction);if(event.type==='done')complete=true;},controller.signal);
        failures=0;
      }catch(e){if(controller.signal.aborted)return;if(++failures>=3)throw e;await new Promise<void>(resolve=>{const timer=setTimeout(resolve,failures*1000);controller.signal.addEventListener('abort',()=>{clearTimeout(timer);resolve();},{once:true});});}}
      if(controller.signal.aborted)return;
      paint();const value=await transport.show(workspace,selected,controller.signal);if(!controller.signal.aborted){for(const action of value.run?.actions??[])actionHandler.current(action);setPendingFinish(value);}
    })().catch(e=>{if(!controller.signal.aborted)setError(errorText(e));});
    return()=>{controller.abort();cancelAnimationFrame(frame);};
  },[runId,selected,workspace,transport,attempt]);
  const changeThread=(id:string|null)=>{if(lock.current||uploading)return;if(id!==null&&id===selected){setHistoryOpen(false);onOpen();return;}setSelected(id);setHistoryOpen(false);dictation.cancel();setPendingFinish(null);setThread(null);setDraft('');setText('');setError('');setAttachments([]);onOpen();};
  async function send(override?:string){const message=override??text;if(lock.current||!message.trim()||!model||uploading)return;lock.current=true;setBusy(true);setError('');const controller=new AbortController();mutation.current=controller;
    try {let id=selected;if(id&&active(thread)){await transport.cancel(workspace,id,controller.signal);streamRequest.current?.abort();setPendingFinish(null);const stopped=await transport.show(workspace,id,controller.signal);if(controller.signal.aborted)return;setThread(stopped);setDraft('');}if(!id){const created=await transport.create(workspace,controller.signal);id=created.id;createdSelection.current=id;setSelected(id);}
      const input={text:message.trim(),model,entries:contextOn?(file?[file]:folder?[folder]:[]):[],attachments:attachments.map(file=>file.id)};
      const fingerprint=JSON.stringify(input);if(pendingRequest.current?.fingerprint!==fingerprint)pendingRequest.current={fingerprint,key:randomId()};
      await transport.send(workspace,id,{key:pendingRequest.current.key,...input},controller.signal);
      const value=await transport.show(workspace,id,controller.signal);if(!controller.signal.aborted){for(const action of value.run?.actions??[])actionHandler.current(action);setThread(value);setText(current=>current===message?'':current);setAttachments([]);setDraft('');pendingRequest.current=null;}
    }catch(e){if(!controller.signal.aborted)setError(errorText(e));}finally{lock.current=false;if(alive.current)setBusy(false);}
  }
  async function stop(){if(!selected||lock.current)return;lock.current=true;setBusy(true);const controller=new AbortController();mutation.current=controller;try{await transport.cancel(workspace,selected,controller.signal);streamRequest.current?.abort();setPendingFinish(null);const value=await transport.show(workspace,selected,controller.signal);if(!controller.signal.aborted){setThread(value);setDraft('');}}catch(e){if(!controller.signal.aborted)setError(errorText(e));}finally{lock.current=false;if(alive.current)setBusy(false);}}
  useLayoutEffect(()=>{setPanelWidth(width);const geometry=preview?target.closest<HTMLElement>('.fms-preview-dialog'):target;const root=target.closest<HTMLElement>('.fms-root');root?.style.setProperty('--fms-chat-space',width+'px');geometry?.style.setProperty('--fms-chat-space',width+'px');return()=>{geometry?.style.removeProperty('--fms-chat-space');};},[target,width,preview,setPanelWidth]);
  useEffect(()=>{if(thread?.run?.actions?.length&&changedRun.current!==thread.run.id){changedRun.current=thread.run.id;onMutation();}},[thread,onMutation]);
  const running=active(thread);
  async function submit(){if(dictating){const message=await dictation.finish();if(message.trim())await send(message);}else if(running&&!text.trim())await stop();else await send();}
  const showStop=running&&!text.trim()&&!dictating;
  const recording=dictation.state==='listening'||dictation.state==='stopping';
  const content=<aside ref={panel} hidden={!open} aria-label={t.assistantAiAssistant} className={`fms-assistant${full?' is-fullscreen':''}${preview?' in-preview':''}`} style={{'--fms-chat-width':width+'px'} as CSSProperties}>
    {!full&&<div className="fms-assistant-resize" role="separator" aria-label={t.assistantChatWidth} aria-orientation="vertical" aria-valuemin={320} aria-valuemax={800} aria-valuenow={width} tabIndex={0} onBlur={persistWidth} onKeyDown={e=>{if(e.key==='Home'||e.key==='End'){e.preventDefault();setWidth(e.key==='Home'?320:800);return;}if(e.key==='ArrowLeft'||e.key==='ArrowRight'){e.preventDefault();setWidth(v=>Math.max(320,Math.min(800,v+(e.key==='ArrowLeft'?20:-20))));}}} onPointerDown={e=>{e.preventDefault();e.currentTarget.setPointerCapture(e.pointerId);}} onPointerMove={e=>{if(e.currentTarget.hasPointerCapture(e.pointerId)){const r=target.getBoundingClientRect();setWidth(Math.max(320,Math.min(800,r.width-48,r.right-e.clientX)));}}} onPointerUp={e=>{if(e.currentTarget.hasPointerCapture(e.pointerId))e.currentTarget.releasePointerCapture(e.pointerId);persistWidth();}}/>}
    <header className="fms-assistant-header">
      <div className="fms-assistant-heading"><Button isIconOnly variant="secondary" size="sm" aria-label={preview?(t.assistantBackToFileInformation):(t.assistantCloseChat)} onPress={onClose}><Icon icon={ArrowRight01Icon} size={22} strokeWidth={1.5}/></Button><Dropdown isOpen={profileOpen} onOpenChange={setProfileOpen}><Button data-fms-popover={storageKey+'.profile'} variant="ghost" className="fms-assistant-profile-trigger" aria-label={t.assistantChooseAssistant}><Character config={character} size={32} state={running?'thinking':'idle'}/><span>{profile.name}</span><Icon icon={ArrowDown01Icon} size={18} strokeWidth={1.5}/></Button><Dropdown.Popover data-fms-popover={storageKey+'.profile'} isNonModal className="fms-assistant-agent-popover" placement="bottom start" UNSTABLE_portalContainer={target}><Dropdown.Menu aria-label={t.assistantAssistants} selectionMode="single" selectedKeys={['current']}><Dropdown.Item id="current" textValue={profile.name}><Character config={character} size={24} animate={false}/><Label>{profile.name}</Label><Dropdown.ItemIndicator className="fms-assistant-agent-check"/></Dropdown.Item>{transport.profile&&transport.saveProfile&&<Dropdown.Item id="customize" textValue={t.assistantCustomizeAssistant} onAction={()=>{setProfileError('');setNameDraft(null);setEditingProfile({...profile});}}><Icon icon={Edit02Icon} size={20}/><Label>{t.assistantCustomizeAssistant}</Label></Dropdown.Item>}</Dropdown.Menu></Dropdown.Popover></Dropdown></div>
      <div className="fms-assistant-model"><Button isIconOnly variant="secondary" size="sm" aria-label={t.assistantChatHistory} aria-pressed={historyOpen} onPress={()=>setHistoryOpen(!historyOpen)}><Icon icon={HistoryIcon} size={22} strokeWidth={1.5}/></Button><Select isOpen={modelOpen} onOpenChange={setModelOpen} className="fms-assistant-model-select" aria-label={t.assistantAiModel} value={model} onChange={value=>{if(typeof value==='string')setModel(value);}} isDisabled={busy||running} variant="secondary"><Select.Trigger data-fms-popover={storageKey+'.model'} className="fms-assistant-model-trigger"><Select.Value className="fms-assistant-model-value">{configuration.models.find(item=>item.id===model)?.label??'Auto'}</Select.Value><Select.Indicator className="fms-assistant-model-indicator"/></Select.Trigger><Select.Popover data-fms-popover={storageKey+'.model'} isNonModal className="fms-assistant-model-popover" UNSTABLE_portalContainer={target}><div className="fms-assistant-model-labels"><span>{t.assistantModels}</span><span>{t.assistantUsage}</span></div><ListBox>{configuration.models.map(item=><ListBox.Item key={item.id} id={item.id} textValue={item.label}><Label>{item.label}</Label><span className="fms-assistant-weight" aria-label={t.assistantUsageWeight.replace('{weight}',item.usageWeight.toLocaleString(locale))}>{'●'.repeat(item.usageWeight)}</span><ListBox.ItemIndicator/></ListBox.Item>)}</ListBox></Select.Popover></Select><span className="fms-assistant-toolbar-space"/><Button className="fms-assistant-new-chat" variant="secondary" size="sm" aria-label={t.assistantNewAiChat} isDisabled={busy} onPress={()=>changeThread(null)}>{t.assistantNewChat}</Button><Button isIconOnly variant="secondary" size="sm" aria-label={t.assistantFullScreen} aria-pressed={full} onPress={()=>setFull(v=>!v)}><Icon icon={full?CollapseIcon:ExpandIcon} size={22} strokeWidth={1.5}/></Button></div>
    </header>
    {loading?<div className="fms-assistant-messages"><Spinner/></div>:!thread?.messages.length?<div className="fms-assistant-messages"><div className="fms-assistant-welcome"><p>{file?(t.assistantFileWelcome):(t.assistantWorkspaceWelcome)}</p><Character config={character} size={220}/>{transport.profile&&transport.saveProfile&&<Button className="fms-assistant-customize" size="sm" variant="secondary" onPress={()=>{setProfileError('');setNameDraft(null);setEditingProfile({...profile});}}>{t.assistantCustomize}</Button>}</div></div>:<VirtualAssistantMessages key={thread.id} messages={thread.messages} older={!!thread.nextCursor} newer={!!thread.newerCursor} busy={paging} error={pagingError} load={loadMessages} render={message=><article key={message.id} className={'fms-assistant-message is-'+message.role}><div className="fms-assistant-message-heading">{message.role==='assistant'?<Character config={character} size={24} animate={false}/>:<span className="fms-assistant-user-avatar"><Icon icon={UserIcon} size={14}/></span>}<strong>{message.role==='user'?userName:profile.name}</strong></div>{message.attachments?.length? <div className="fms-assistant-sent-files">{message.attachments.map(item=><span key={item.id}><Icon icon={File01Icon} size={14}/>{item.name}</span>)}</div>:null}{message.role==='assistant'?<AssistantMarkdown text={message.content}/>:<p>{message.content}</p>}{message.role==='assistant'&&<div className="fms-assistant-message-actions"><Button size="sm" variant="secondary" onPress={()=>{void navigator.clipboard.writeText(message.content).then(()=>setCopied(message.id)).catch(e=>setError(errorText(e)));}}><Icon icon={copied===message.id?CheckmarkCircle01Icon:Copy01Icon} size={14}/>{copied===message.id?(t.assistantCopied):(t.assistantCopy)}</Button></div>}</article>} stream={running&&!thread.newerCursor?<article className="fms-assistant-message is-assistant"><div className="fms-assistant-message-heading"><Character config={character} size={24} state={draft?'speaking':'thinking'}/><strong>{profile.name}</strong></div>{draft?<div className="fms-assistant-stream-text"><AssistantMarkdown text={visibleDraft}/></div>:<span className="fms-assistant-thinking" role="status">{t.assistantThinking}</span>}</article>:null}/>}
    {error&&<div className="fms-assistant-error" role="alert">{error}{selected&&<Button size="sm" variant="ghost" onPress={()=>setAttempt(v=>v+1)}>{t.assistantReconnect}</Button>}</div>}
    {thread?.run?.usage&&<div className="fms-assistant-usage" aria-label={t.assistantUsage}>{t.assistantTokenCount.replace('{count}',((thread.run.usage.input_tokens??0)+(thread.run.usage.output_tokens??0)).toLocaleString(locale))}</div>}
    <form className="fms-assistant-composer" onSubmit={e=>{e.preventDefault();void submit();}}>
      <input ref={fileInput} className="fms-assistant-file-input" type="file" accept=".pdf,.png,.jpg,.jpeg,.webp,.txt,.md,.csv,.json" multiple onChange={e=>void uploadFiles(e.target.files)}/>
      {attachments.length>0&&<div className="fms-assistant-attachments">{attachments.map(item=><Button key={item.id} size="sm" variant="secondary" onPress={()=>{const controller=new AbortController();uploadRequest.current=controller;const discard=transport.discardAttachment?.(workspace,item.id,controller.signal)??Promise.resolve();void discard.then(()=>{if(!controller.signal.aborted)setAttachments(values=>values.filter(value=>value.id!==item.id));}).catch(e=>{if(!controller.signal.aborted)setError(errorText(e));});}}><Icon icon={File01Icon} size={14}/><span>{item.name}</span><Icon icon={Cancel01Icon} size={14}/></Button>)}</div>}
      {(file||folder)&&<Button size="sm" className="fms-assistant-context" variant="secondary" aria-pressed={contextOn} onPress={()=>setContextOn(v=>!v)}><Icon icon={file?File01Icon:Folder01Icon} size={16} strokeWidth={1.5}/>{file?(t.assistantCurrentFile):(t.assistantCurrentFolder)}<Icon icon={contextOn?Cancel01Icon:Add01Icon} size={14} strokeWidth={1.5}/></Button>}
      <TextArea ref={textarea} aria-label={t.assistantMessageTheAssistant} placeholder={file?(t.assistantAskAiAboutThisFile):folder?(t.assistantAskAiAboutThisFolder):(t.assistantAskAnything)} value={dictating?[text,dictation.interim].filter(Boolean).join(' '):text} readOnly={dictating} onChange={e=>setText(e.target.value)} maxLength={8000} rows={1} onKeyDown={e=>{if(e.key==='Escape'&&dictating){e.preventDefault();e.stopPropagation();dictation.cancel();}else if(e.key==='Enter'&&!e.shiftKey&&!e.nativeEvent.isComposing){e.preventDefault();void submit();}}}/>
      <div className="fms-assistant-composer-bottom" data-dictation={dictation.state}>{recording?<><Button isIconOnly variant="secondary" className="fms-dictation-cancel" aria-label={t.assistantCancelDictation} onPress={dictation.cancel}><Icon icon={Cancel01Icon} size={20}/></Button><DictationWaveform analyser={dictation.analyser} label={t.assistantMicrophoneSignal} paused={dictation.state==='stopping'}/><Button isIconOnly variant="secondary" className="fms-dictation-finish" aria-label={t.assistantFinishDictation} isDisabled={dictation.state==='stopping'} onPress={()=>void dictation.finish()}>{dictation.state==='stopping'?<Spinner size="sm"/>:<span className="fms-stop-square"/>}</Button></>:<>{transport.upload&&<Button isIconOnly variant="ghost" size="sm" aria-label={t.assistantUploadFileToChat} className="fms-assistant-add-trigger" isDisabled={uploading||busy||dictating||attachments.length>=5} onPress={()=>fileInput.current?.click()}>{uploading?<Spinner size="sm"/>:<Icon icon={Add01Icon} size={20} strokeWidth={1.5}/>}</Button>}<Dropdown isOpen={actionsOpen} onOpenChange={setActionsOpen}><Button data-fms-popover={storageKey+'.actions'} variant="ghost" size="sm" className="fms-assistant-actions-trigger" isDisabled={dictating}>{t.assistantActions}</Button><Dropdown.Popover data-fms-popover={storageKey+'.actions'} isNonModal placement="top start" UNSTABLE_portalContainer={target}><Dropdown.Menu aria-label={t.assistantAiActions}><Dropdown.Item id="summarize" onAction={()=>applyAction(t.assistantSummarizeFilePrompt)}>{t.assistantSummarizeFile}</Dropdown.Item><Dropdown.Item id="rename" onAction={()=>applyAction(t.assistantSuggestNamePrompt)}>{t.assistantSuggestAName}</Dropdown.Item><Dropdown.Item id="organize" onAction={()=>applyAction(t.assistantOrganizeFolderPrompt)}>{t.assistantOrganizeFolder}</Dropdown.Item></Dropdown.Menu></Dropdown.Popover></Dropdown><span className="fms-assistant-composer-hint"/>{dictation.supported&&<Button isIconOnly variant="ghost" size="sm" className="fms-assistant-dictate" aria-label={dictation.state==='starting'?(t.assistantStartingMicrophone):(t.assistantDictate)} aria-description={!dictation.supported?(t.assistantDictationUnavailable):undefined} data-loading={dictation.state==='starting'||undefined} isDisabled={busy||uploading||loading} onPress={()=>{if(dictation.state==='starting')dictation.cancel();else{setError('');void dictation.start(text);}}}>{dictation.state==='starting'?<Spinner size="sm"/>:<Icon icon={Mic01Icon} size={20} strokeWidth={1.5}/>}</Button>}</>}
        <Button type="submit" isIconOnly size="sm" className="fms-assistant-submit" data-stopping={showStop||undefined} aria-label={showStop?(t.assistantStop):(t.commentSend)} isDisabled={busy||loading||uploading||dictation.state==='starting'||dictation.state==='stopping'||(!showStop&&!text.trim()&&!dictation.interim.trim())}>{busy?<Spinner size="sm"/>:showStop?<span className="fms-stop-square"/>:<Icon icon={ArrowUp02Icon} size={22} strokeWidth={1.5}/>}</Button></div>
    </form>
  </aside>;
  return <>{createPortal(content,host)}{createPortal(<AnimatePresence>{historyOpen&&<motion.aside initial={{x:reduce?0:'-100%'}} animate={{x:0}} exit={{x:reduce?0:'-100%'}} transition={{duration:reduce?0:.24,ease:[.2,.8,.2,1]}} className="fms-assistant-history-drawer" aria-label={t.assistantChatHistory} onKeyDown={e=>{if(e.key==='Escape'){e.preventDefault();e.stopPropagation();setHistoryOpen(false);}}}><header><h2>{t.assistantChatHistory}</h2><Button size="sm" variant="secondary" onPress={()=>changeThread(null)}>{t.assistantNewAiChatLabel}</Button><Button isIconOnly size="sm" variant="secondary" aria-label={t.assistantCloseHistory} onPress={()=>setHistoryOpen(false)}><Icon icon={ArrowLeft01Icon} size={20} strokeWidth={1.5}/></Button></header><div className="fms-assistant-history-search"><Icon icon={Search01Icon} size={20} strokeWidth={1.5}/><Input variant="secondary" aria-label={t.assistantSearchChats} placeholder={t.assistantSearchChatsPlaceholder} value={historySearch} onChange={e=>setHistorySearch(e.target.value)} autoFocus/></div><div className="fms-assistant-history"><h3><Icon icon={HistoryIcon} size={14} strokeWidth={1.5}/>{t.assistantRecents}</h3><VirtualAssistantHistory key={workspace+historyQuery} load={(cursor,signal)=>transport.list(workspace,cursor,signal,historyQuery)} render={original=>{const item=historyOverrides[original.id]===undefined?original:historyOverrides[original.id];return item?<div key={item.id} className="fms-assistant-history-row" data-active={selected===item.id||undefined}><Button className="fms-assistant-history-link" variant="ghost" aria-label={item.title} aria-pressed={selected===item.id} isDisabled={historyBusy} onPress={()=>changeThread(item.id)}><Character config={character} size={20} animate={false}/><span>{item.title}</span></Button>{transport.rename&&transport.remove&&<Dropdown><Button className="fms-assistant-history-menu" isIconOnly variant="ghost" size="sm" aria-label={(t.assistantChatOptionsPrefix)+item.title} isDisabled={historyBusy}><Icon icon={MoreHorizontalIcon} size={18} strokeWidth={1.5}/></Button><Dropdown.Popover className="fms-assistant-history-popover" isNonModal placement="bottom end" UNSTABLE_portalContainer={target}><Dropdown.Menu aria-label={t.assistantChatOptions}><Dropdown.Item id="rename" onAction={()=>{setError('');setRenameTitle(item.title);setRenameChat(item);}}><Icon icon={Edit02Icon} size={16}/>{t.assistantRename}</Dropdown.Item><Dropdown.Item id="delete" className="fms-assistant-delete-action" onAction={()=>void manageChat('remove',item)}><Icon icon={Delete02Icon} size={16}/>{t.assistantDelete}</Dropdown.Item></Dropdown.Menu></Dropdown.Popover></Dropdown>}</div>:null;}}/></div>{deletedChat&&transport.restore&&<div className="fms-assistant-history-feedback" role="status">{t.assistantChatDeleted}<Button size="sm" variant="ghost" isDisabled={historyBusy} onPress={()=>void manageChat('restore',deletedChat)}>{t.drawingUndo}</Button></div>}</motion.aside>}</AnimatePresence>,host)}<Modal><Modal.Backdrop className="fms-assistant-rename-backdrop" isOpen={renameChat!==null} onOpenChange={value=>{if(!value&&!historyBusy)setRenameChat(null);}} UNSTABLE_portalContainer={target}><Modal.Container placement="center" size="sm"><Modal.Dialog aria-label={t.assistantRenameChat}><Modal.CloseTrigger isDisabled={historyBusy}/><Modal.Header><Modal.Heading>{t.assistantRenameChat}</Modal.Heading></Modal.Header><form onSubmit={e=>{e.preventDefault();if(renameChat)void manageChat('rename',renameChat);}}><Modal.Body>{error&&<p role="alert" className="fms-error">{error}</p>}<Input variant="secondary" aria-label={t.assistantChatName} value={renameTitle} maxLength={160} onChange={e=>setRenameTitle(e.target.value)} autoFocus/></Modal.Body><Modal.Footer><Button type="button" variant="secondary" onPress={()=>setRenameChat(null)} isDisabled={historyBusy}>{t.assistantCancel}</Button><Button type="submit" isDisabled={historyBusy||!renameTitle.trim()}>{t.assistantSave}</Button></Modal.Footer></form></Modal.Dialog></Modal.Container></Modal.Backdrop></Modal><Modal>
    <Modal.Backdrop className="fms-assistant-customize-backdrop" isOpen={editingProfile!==null}
      isDismissable={!savingProfile} isKeyboardDismissDisabled={savingProfile}
      onOpenChange={value=>{if(!value&&!savingProfile)setEditingProfile(null);}} UNSTABLE_portalContainer={target}>
      <Modal.Container className="fms-assistant-customize-container" placement="center" size="full">
        <Modal.Dialog className="fms-assistant-customize-dialog" aria-label={t.assistantCustomizeAssistant}>
          <Modal.Header className="fms-assistant-customize-header">
            <Modal.Heading>{t.assistantAssistantAppearance}</Modal.Heading>
            <Button variant="secondary" size="sm" isDisabled={savingProfile} onPress={()=>{if(editingProfile){setProfileError('');setNameDraft(editingProfile.name);}}}>
              <Icon icon={Edit02Icon} size={16}/>{t.assistantEditName}
            </Button>
            <Modal.CloseTrigger isDisabled={savingProfile}/>
          </Modal.Header>
          {editingProfile&&<>
            <Modal.Body>
              <CharacterCreator messages={t} embedded value={editingProfile.character??defaultCharacter}
                onChange={value=>setEditingProfile({...editingProfile,character:value})} label={editingProfile.name}
                footer={<Modal.Footer className="fms-assistant-customize-footer">
                  {nameDraft===null&&profileError&&<p role="alert" className="fms-error">{profileError}</p>}
                  <Button variant="secondary" isDisabled={savingProfile} onPress={()=>setEditingProfile(null)}>{t.assistantCancel}</Button>
                  <Button isDisabled={savingProfile} onPress={()=>void saveProfile()}>{savingProfile&&nameDraft===null?<Spinner size="sm"/>:t.assistantSave}</Button>
                </Modal.Footer>}/>
            </Modal.Body>
            <div ref={setAppearanceDialog} className="fms-assistant-name-portal"/>
            <Modal>
              <Modal.Backdrop className="fms-assistant-name-backdrop" isOpen={nameDraft!==null}
                isDismissable={!savingProfile} isKeyboardDismissDisabled={savingProfile} UNSTABLE_portalContainer={appearanceDialog??target}
                onOpenChange={value=>{if(!value&&!savingProfile){setProfileError('');setNameDraft(null);}}}>
                <Modal.Container placement="center" size="sm">
                  <Modal.Dialog aria-label={t.assistantEditNameHeading}>
                    <form onSubmit={event=>{event.preventDefault();void saveProfile(true);}}>
                      <Modal.Header>
                        <Modal.Heading>{t.assistantEditNameHeading}</Modal.Heading>
                        <p className="fms-assistant-name-hint">{t.assistantEditNameHint}</p>
                      </Modal.Header>
                      <Modal.Body>
                        <Label htmlFor={storageKey+'.name'}>{t.assistantAssistantName}</Label>
                        <Input id={storageKey+'.name'} autoFocus variant="secondary" value={nameDraft??''} maxLength={60}
                          disabled={savingProfile} onChange={event=>setNameDraft(event.target.value)}/>
                        {profileError&&<p role="alert" className="fms-error">{profileError}</p>}
                      </Modal.Body>
                      <Modal.Footer>
                        <Button type="button" variant="secondary" isDisabled={savingProfile} onPress={()=>{setProfileError('');setNameDraft(null);}}>{t.assistantCancel}</Button>
                        <Button type="submit" isDisabled={savingProfile||!nameDraft?.trim()}>{savingProfile?<Spinner size="sm"/>:t.assistantSave}</Button>
                      </Modal.Footer>
                    </form>
                  </Modal.Dialog>
                </Modal.Container>
              </Modal.Backdrop>
            </Modal>
          </>}
        </Modal.Dialog>
      </Modal.Container>
    </Modal.Backdrop>
  </Modal></>;
}


function mergeLatest(current:AssistantThread|null,latest:AssistantThread):AssistantThread {
  if(!current||current.id!==latest.id)return latest;
  if(current.newerCursor)return {...current,run:latest.run};
  const all=[...new Map([...current.messages,...latest.messages].map(m=>[m.id,m])).values()].sort((a,b)=>a.id.localeCompare(b.id)),messages=all.slice(-180);
  return {...latest,messages,nextCursor:all.length>180?messages[0]!.id:current.nextCursor===undefined?latest.nextCursor??null:current.nextCursor,newerCursor:null};
}

function historyOverride(previous:Record<string,AssistantConversation|null>,id:string,value:AssistantConversation|null):Record<string,AssistantConversation|null> {
  return Object.fromEntries([...Object.entries(previous).filter(([key])=>key!==id),[id,value]].slice(-128));
}
