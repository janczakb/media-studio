import {Button,Input,Label,ListBox,Select,Spinner,TextField} from '@heroui/react';
import {useEffect,useRef,useState} from 'react';
import type {StudioTransport,WorkspaceGroup} from '../../contracts';
import {errorText} from '../../ui';
import {useWorkspaceMessages} from '../../workspace-i18n';
import {useManagementMessages} from '../management/shared';
import {WorkspacePeoplePicker,type WorkspaceCandidate} from './WorkspacePeoplePicker';

export function WorkspaceGroupsPanel({workspace,transport,portal}:{workspace:string;transport:StudioTransport;portal:HTMLElement}) {
  const t=useManagementMessages();
  const {tr}=useWorkspaceMessages();
  const [groups,setGroups]=useState<WorkspaceGroup[]>([]);
  const [selected,setSelected]=useState<WorkspaceGroup|null>(null);
  const [editing,setEditing]=useState(false);
  const [removing,setRemoving]=useState<WorkspaceGroup|null>(null);
  const [name,setName]=useState('');
  const [role,setRole]=useState<WorkspaceGroup['role']>('viewer');
  const [members,setMembers]=useState<WorkspaceCandidate[]>([]);
  const [error,setError]=useState('');
  const [busy,setBusy]=useState(false);
  const [refresh,reload]=useState(0);
  const operation=useRef<AbortController|null>(null);

  useEffect(()=>{
    const controller=new AbortController();
    void transport.workspaceGroups?.(workspace,controller.signal).then(result=>{
      if(!controller.signal.aborted)setGroups(result.items);
    }).catch(reason=>{if(!controller.signal.aborted)setError(errorText(reason));});
    return ()=>controller.abort();
  },[workspace,transport,refresh]);
  useEffect(()=>()=>operation.current?.abort(),[workspace,transport]);

  const run=async(action:(signal:AbortSignal)=>Promise<void>)=>{
    if(operation.current)return;
    const controller=new AbortController();
    operation.current=controller;setBusy(true);setError('');
    try{await action(controller.signal);}
    catch(reason){if(!controller.signal.aborted)setError(errorText(reason));}
    finally{if(operation.current===controller)operation.current=null;if(!controller.signal.aborted)setBusy(false);}
  };
  const open=(group:WorkspaceGroup|null)=>{
    setError('');setSelected(group);setName(group?.name??'');setRole(group?.role??'viewer');setMembers([]);
    if(!group){setEditing(true);return;}
    void run(async signal=>{
      const result=await transport.workspaceGroup!(workspace,group.id,signal);
      if(signal.aborted)return;
      setMembers(result.members.map(member=>({...member,role:group.role,canRemove:true})));
      setEditing(true);
    });
  };

  if(!transport.workspaceGroup||!transport.saveWorkspaceGroup||!transport.deleteWorkspaceGroup)return null;
  return <section className="fms-workspace-invitation-table">
    <div className="fms-workspace-access-title"><h3>{t.accessGroups}</h3>
      <Button size="sm" variant="secondary" isDisabled={busy||editing} onPress={()=>open(null)}>{t.newAccessGroup}</Button>
    </div>
    {error&&<p className="fms-error" role="alert">{error}</p>}
    {busy&&<Spinner size="sm" aria-label={t.loading}/>}
    {groups.length>0&&<ul className="fms-audit-events">{groups.map(group=><li key={group.id}>
      <strong>{group.name}</strong><span>{tr(group.role==='editor'?'roleeditor':'roleviewer')}</span>
      <small>{t.accessGroupMembers}: {group.membersCount}</small>
      <div>
        <Button size="sm" variant="ghost" isDisabled={busy||editing} onPress={()=>open(group)}>{t.canEdit}</Button>
        <Button size="sm" variant="ghost" isDisabled={busy||editing} onPress={()=>setRemoving(group)}>{tr('remove')}</Button>
      </div>
    </li>)}</ul>}
    {removing&&<div role="group" aria-label={t.removeAccessGroup}>
      <p>{t.removeAccessGroupHint}</p>
      <Button size="sm" isDisabled={busy} variant="secondary" onPress={()=>setRemoving(null)}>{t.cancel}</Button>
      <Button size="sm" isDisabled={busy} variant="danger" onPress={()=>void run(async signal=>{
        await transport.deleteWorkspaceGroup!(workspace,removing.id,removing.revision,signal);
        if(!signal.aborted){setRemoving(null);reload(value=>value+1);}
      })}>{tr('remove')}</Button>
    </div>}
    {editing&&<div className="fms-rights-fields">
      <TextField isDisabled={busy} value={name} onChange={setName}><Label>{t.accessGroupName}</Label><Input variant="secondary" maxLength={100}/></TextField>
      <Select variant="secondary" value={role} isDisabled={busy} onChange={key=>{if(key==='editor'||key==='viewer')setRole(key);}}>
        <Label>{t.access}</Label><Select.Trigger><Select.Value/><Select.Indicator/></Select.Trigger>
        <Select.Popover UNSTABLE_portalContainer={portal}><ListBox>
          <ListBox.Item id="viewer" textValue={tr('roleviewer')}><Label>{tr('roleviewer')}</Label><ListBox.ItemIndicator/></ListBox.Item>
          <ListBox.Item id="editor" textValue={tr('roleeditor')}><Label>{tr('roleeditor')}</Label><ListBox.ItemIndicator/></ListBox.Item>
        </ListBox></Select.Popover>
      </Select>
      <WorkspacePeoplePicker showRoles={false} candidateSource="members" workspace={workspace} transport={transport}
        value={members} onChange={value=>{if(value.length<=100)setMembers(value);}} portal={portal} disabled={busy}/>
      <div>
        <Button size="sm" variant="secondary" isDisabled={busy} onPress={()=>setEditing(false)}>{t.cancel}</Button>
        <Button size="sm" isDisabled={busy||!name.trim()} onPress={()=>void run(async signal=>{
          await transport.saveWorkspaceGroup!(workspace,selected?.id??null,{
            name:name.trim(),role,members:members.map(({type,id})=>({type,id})),
            ...(selected?{revision:selected.revision}:{}),
          },signal);
          if(!signal.aborted){setEditing(false);reload(value=>value+1);}
        })}>{t.save}</Button>
      </div>
    </div>}
  </section>;
}
