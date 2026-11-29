import {WorkspaceAccessSettings} from './WorkspaceAccessSettings';
import {validWorkspaceName} from '../../workspace-name';
import {useWorkspaceMessages} from '../../workspace-i18n';
import {Button,Checkbox,Input,Label,ListBox,Modal,Radio,RadioGroup,Select,Spinner,Tabs,TextField} from '@heroui/react';
import {Copy01Icon,Delete02Icon,Tick02Icon,XIcon} from '@hugeicons/core-free-icons';
import {useEffect,useRef,useState} from 'react';
import type {Workspace,StudioTransport,WorkspaceOperation} from '../../contracts';
import {WorkspaceEmojiPicker,WorkspaceMark} from './WorkspaceEmojiPicker';
import {Icon,errorText} from '../../ui';
export function WorkspaceRenameDialog({workspace,workspaces,transport,portal,onSaved,onClose,onDeleted,multiple}:{workspace:Workspace;workspaces:Workspace[];transport:StudioTransport;portal:HTMLElement;onSaved:(value:Workspace)=>void;onClose:()=>void;onDeleted:(target?:string|null)=>void;multiple:boolean}){
 const {tr}=useWorkspaceMessages();
 const [selectPortal,setSelectPortal]=useState<HTMLDivElement|null>(null);
 const [tab,setTab]=useState('general');
 const [copyStatus,setCopyStatus]=useState<'copied'|'failed'|null>(null);
 const workspaceIdInput=useRef<HTMLInputElement>(null);

 async function copyWorkspaceId() {
   try {
     await navigator.clipboard.writeText(workspace.id);
     setCopyStatus('copied');
   } catch {
     workspaceIdInput.current?.focus();
     workspaceIdInput.current?.select();
     setCopyStatus('failed');
   }
 }
 const [emoji,setEmoji]=useState(workspace.emoji??null);
 const [name,setName]=useState(workspace.name),[removing,setRemoving]=useState(false),[confirmation,setConfirmation]=useState(''),[ack,setAck]=useState(false),[busy,setBusy]=useState(false),[error,setError]=useState('');
 const targets=workspaces.filter(w=>w.id!==workspace.id&&w.role==='owner');const [mode,setMode]=useState<'move'|'delete'>(targets.length?'move':'delete'),[target,setTarget]=useState(targets[0]?.id??'');
 const key='fms.workspace-operation.'+workspace.id;const [operation,setOperation]=useState<WorkspaceOperation|null>(null),[resumeId]=useState(()=>{try{return localStorage.getItem(key);}catch{return null;}});
 const request=useRef<AbortController|null>(null),deleted=useRef(onDeleted);deleted.current=onDeleted;useEffect(()=>()=>request.current?.abort(),[]);
 useEffect(()=>{if(!transport.workspaceOperation||!resumeId&&!operation?.id||operation?.state==='completed')return;const c=new AbortController();let timer:ReturnType<typeof setTimeout>;const poll=async()=>{try{const next=await transport.workspaceOperation!(operation?.id??resumeId!,c.signal);if(c.signal.aborted)return;setOperation(next);if(next.state==='completed'){try{localStorage.removeItem(key);}catch{}deleted.current(next.target);onClose();return;}if(next.state!=='failed')timer=setTimeout(()=>{if(document.hidden){timer=setTimeout(poll,1500);}else void poll();},1500);}catch(e){if(!c.signal.aborted)setError(errorText(e));}};void poll();return()=>{c.abort();clearTimeout(timer);};},[operation?.id,operation?.state==='completed',operation?.state==='failed',resumeId,transport,key]);
 const running=operation!==null&&operation.state!=='failed';
 async function save(){if(busy||!validWorkspaceName(name)||!transport.updateWorkspace)return;const c=new AbortController();request.current=c;setBusy(true);setError('');try{const w=await transport.updateWorkspace(workspace.id,name.trim(),c.signal,workspace.workspaceType?{emoji}:undefined);if(!c.signal.aborted){onSaved(w);onClose();}}catch(e){if(!c.signal.aborted)setError(errorText(e));}finally{if(!c.signal.aborted)setBusy(false);}}
 async function remove(){if(busy||confirmation!==workspace.name||!ack||!transport.retireWorkspace)return;const c=new AbortController();request.current=c;setBusy(true);setError('');try{const op=await transport.retireWorkspace(workspace.id,{confirmName:confirmation,mode,...(mode==='move'?{target}:{})},c.signal);if(!c.signal.aborted){try{localStorage.setItem(key,op.id);}catch{}setOperation(op);}}catch(e){if(!c.signal.aborted)setError(errorText(e));}finally{if(!c.signal.aborted)setBusy(false);}}
 async function makeDefault(){if(busy||!transport.makeDefaultWorkspace)return;const c=new AbortController();request.current=c;setBusy(true);try{const w=await transport.makeDefaultWorkspace(workspace.id,c.signal);if(!c.signal.aborted){onSaved(w);onClose();}}catch(e){if(!c.signal.aborted)setError(errorText(e));}finally{if(!c.signal.aborted)setBusy(false);}}
 async function retry(){if(!operation||!transport.retryWorkspaceOperation)return;const c=new AbortController();request.current=c;try{setOperation(await transport.retryWorkspaceOperation(operation.id,c.signal));setError('');}catch(e){setError(errorText(e));}}
 return <Modal><Modal.Backdrop className="fms-workspace-backdrop" isOpen isDismissable={!busy} onOpenChange={open=>{if(!open&&!busy)onClose();}} UNSTABLE_portalContainer={portal}><Modal.Container placement="center" size="md"><Modal.Dialog className="fms-workspace-dialog" aria-label={tr('workspaceSettings')}>
 <Modal.Header className="fms-workspace-head"><span className="fms-workspace-mark">{workspace.workspaceType&&!removing&&!operation?<WorkspaceEmojiPicker value={emoji} onChange={setEmoji} portal={selectPortal??portal} disabled={busy}/>:<WorkspaceMark emoji={emoji} size={24}/>}</span><div><Modal.Heading>{tr('workspaceSettings')}</Modal.Heading><p>{workspace.name}</p></div><Button isIconOnly variant="secondary" aria-label={tr('close')} isDisabled={busy} onPress={onClose}><Icon icon={XIcon} size={22}/></Button></Modal.Header>
 <Modal.Body><div className="fms-workspace-form">{operation?<div className="fms-workspace-progress" role="status">{running&&<Spinner size="sm"/>}<h3>{operation.state==='failed'?(tr('operationPaused')):(tr('removingWorkspace'))}</h3><p>{tr('itemsProcessed')}{operation.processed}</p><p>{operation.error??(tr('progressIsSavedYouCanClose'))}</p>{operation.state==='failed'&&<Button variant="secondary" onPress={()=>void retry()}>{tr('retryOperation')}</Button>}</div>:removing?<>
 <div className="fms-workspace-warning"><Icon icon={Delete02Icon} size={20}/><div><h3>{tr('removeWorkspace')}</h3><p>{tr('chooseWhatHappensToItsContents')}</p></div></div>
 <RadioGroup aria-label={tr('workspaceContents')} value={mode} onChange={v=>{if(v==='move'||v==='delete')setMode(v);}}><Radio value="move" isDisabled={!targets.length}><Radio.Content><Radio.Control><Radio.Indicator/></Radio.Control><Label>{tr('moveFilesToAnotherWorkspace')}</Label></Radio.Content></Radio><Radio value="delete"><Radio.Content><Radio.Control><Radio.Indicator/></Radio.Control><Label>{tr('permanentlyDeleteFiles')}</Label></Radio.Content></Radio></RadioGroup>
 {mode==='move'&&<Select variant="secondary" aria-label={tr('destinationWorkspace')} value={target} onChange={v=>{if(typeof v==='string')setTarget(v);}}><Label>{tr('destinationWorkspace')}</Label><Select.Trigger><Select.Value/><Select.Indicator/></Select.Trigger><Select.Popover UNSTABLE_portalContainer={selectPortal??portal}><ListBox>{targets.map(w=><ListBox.Item id={w.id} key={w.id} textValue={w.name}><Label>{w.name}</Label><ListBox.ItemIndicator/></ListBox.Item>)}</ListBox></Select.Popover></Select>}
 <TextField value={confirmation} onChange={setConfirmation}><Label>{tr('typeTheWorkspaceNameToConfirm')}</Label><Input variant="secondary" placeholder={workspace.name} autoComplete="off"/></TextField>
 <Checkbox isSelected={ack} onChange={setAck}><Checkbox.Content><Checkbox.Control><Checkbox.Indicator/></Checkbox.Control><Label>{tr('iUnderstandThisCannotBeUndone')}</Label></Checkbox.Content></Checkbox>
 </>:<Tabs className="fms-workspace-settings-tabs" selectedKey={tab} onSelectionChange={value=>{if(!busy)setTab(String(value));}}><Tabs.ListContainer className="fms-workspace-tabs-size"><Tabs.List aria-label={tr('workspaceSettings')}><Tabs.Tab className="whitespace-nowrap shrink-0 w-auto" id="general" isDisabled={busy}>{tr('generalSettings')}<Tabs.Indicator/></Tabs.Tab><Tabs.Tab className="whitespace-nowrap shrink-0 w-auto" id="access" isDisabled={busy}>{tr('peopleAndAccess')}<Tabs.Indicator/></Tabs.Tab></Tabs.List></Tabs.ListContainer><Tabs.Panel id="general" className="p-0"><div className="fms-workspace-general"><TextField value={name} onChange={setName} isDisabled={busy}><Label>{tr('workspaceName')}</Label><Input variant="secondary" minLength={3} maxLength={15}/></TextField>
 <div className="fms-workspace-id">
   <div className="fms-workspace-id-row">
     <TextField value={workspace.id} isReadOnly>
       <Label>{tr('workspaceId')}</Label>
       <Input ref={workspaceIdInput} variant="secondary" dir="ltr" onFocus={event=>event.currentTarget.select()}/>
     </TextField>
     <Button variant="secondary" isIconOnly aria-label={tr('copyWorkspaceId')} onPress={()=>void copyWorkspaceId()}>
       <Icon icon={copyStatus==='copied'?Tick02Icon:Copy01Icon} size={18}/>
     </Button>
   </div>
   <span role="status" className={copyStatus==='failed'?'fms-muted':'sr-only'}>
     {copyStatus==='copied'?tr('workspaceIdCopied'):copyStatus==='failed'?tr('workspaceIdCopyFailed'):null}
   </span>
 </div>
 {multiple&&workspace.workspaceType!=='personal'&&<div className="fms-workspace-default-row"><div><strong>{tr('defaultWorkspace')}</strong><p>{tr('theWorkspaceStudioOpensFirst')}</p></div>{workspace.isDefault?<span>{tr('default')}</span>:transport.makeDefaultWorkspace&&<Button variant="secondary" isDisabled={busy} onPress={()=>void makeDefault()}>{tr('setAsDefault')}</Button>}</div>}{multiple&&transport.retireWorkspace&&<div className="fms-workspace-danger"><div><strong>{tr('removeWorkspace')}</strong><p>{workspace.isDefault?(tr('chooseADifferentDefaultWorkspaceBefore')):(tr('moveItsContentsOrPermanentlyDelete'))}</p></div><Button variant="danger-soft" isDisabled={busy||!!workspace.isDefault} onPress={()=>setRemoving(true)}>{tr('remove')}</Button></div>}</div></Tabs.Panel><Tabs.Panel id="access" className="p-0">{tab==='access'&&<WorkspaceAccessSettings workspace={workspace} transport={transport} portal={selectPortal??portal}/>}</Tabs.Panel></Tabs>}{error&&<p role="alert" className="fms-error">{error}</p>}</div></Modal.Body>
 <Modal.Footer>{operation?<Button variant="secondary" onPress={onClose}>{tr('close')}</Button>:<><Button variant="secondary" isDisabled={busy} onPress={()=>removing?setRemoving(false):onClose()}>{removing?(tr('back')):(tr('cancel'))}</Button><Button variant={removing?'danger':'primary'} isDisabled={busy||(removing?(!ack||confirmation!==workspace.name||mode==='move'&&!target):!validWorkspaceName(name))} onPress={()=>void(removing?remove():save())}>{busy&&<Spinner size="sm"/>}{removing?(tr('removeWorkspace')):(tr('saveChanges'))}</Button></>}</Modal.Footer>
 <div ref={setSelectPortal}/></Modal.Dialog></Modal.Container></Modal.Backdrop></Modal>;
}
