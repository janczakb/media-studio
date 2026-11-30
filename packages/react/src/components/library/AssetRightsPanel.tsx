import {Button,Checkbox,Input,Label,Spinner,TextField} from '@heroui/react';
import {useEffect,useRef,useState} from 'react';
import type {AssetRights,StudioTransport} from '../../contracts';
import {errorText} from '../../ui';
import {useManagementMessages} from '../management/shared';

function localTime(iso:string|null):string {
  if(!iso)return '';
  const date=new Date(iso);
  return Number.isFinite(date.getTime())
    ? new Date(date.getTime()-date.getTimezoneOffset()*60000).toISOString().slice(0,16)
    : '';
}

export function AssetRightsPanel({workspace,entry,transport,onSaved}:{
  workspace:string;entry:string;transport:StudioTransport;onSaved:(revision:number)=>void;
}) {
  const t=useManagementMessages();
  const [open,setOpen]=useState(false);
  const [rights,setRights]=useState<AssetRights|null>(null);
  const [expiry,setExpiry]=useState('');
  const [error,setError]=useState('');
  const [busy,setBusy]=useState(false);
  const [saved,setSaved]=useState(false);
  const [attempt,retry]=useState(0);
  const mutation=useRef<AbortController|null>(null);

  useEffect(()=>{
    if(!open||!transport.assetRights)return;
    const controller=new AbortController();
    setRights(null);setError('');setSaved(false);
    void transport.assetRights(workspace,entry,controller.signal).then(value=>{
      if(!controller.signal.aborted){setRights(value);setExpiry(localTime(value.expiresAt));}
    }).catch(reason=>{if(!controller.signal.aborted)setError(errorText(reason));});
    return ()=>controller.abort();
  },[open,transport,workspace,entry,attempt]);
  useEffect(()=>()=>mutation.current?.abort(),[workspace,entry,transport]);

  const save=async()=>{
    if(!rights||!transport.updateAssetRights||mutation.current)return;
    const controller=new AbortController();
    mutation.current=controller;setBusy(true);setError('');setSaved(false);
    try{
      const updated=await transport.updateAssetRights(workspace,entry,{
        ...rights, license:rights.license?.trim()||null,
        expiresAt:expiry?new Date(expiry).toISOString():null,
      },controller.signal);
      if(!controller.signal.aborted){setRights(updated);setSaved(true);onSaved(updated.revision);}
    }catch(reason){if(!controller.signal.aborted)setError(errorText(reason));}
    finally{if(mutation.current===controller)mutation.current=null;if(!controller.signal.aborted)setBusy(false);}
  };

  return <details className="fms-inspector-insights" onToggle={event=>setOpen(event.currentTarget.open)}>
    <summary>{t.assetRights}</summary>
    {open&&<div className="fms-rights-fields">
      {!rights&&!error&&<Spinner size="sm" aria-label={t.loading}/>}
      {error&&<p role="alert" className="fms-error">{error} <Button size="sm" variant="tertiary" onPress={()=>retry(value=>value+1)}>{t.retry}</Button></p>}
      {rights&&<>
        <TextField value={rights.license??''} isDisabled={busy} onChange={license=>{setRights({...rights,license});setSaved(false);}}><Label>{t.assetLicense}</Label><Input variant="secondary" maxLength={500}/></TextField>
        <TextField value={expiry} isDisabled={busy} onChange={value=>{setExpiry(value);setSaved(false);}}><Label>{t.assetRightsExpiry}</Label><Input variant="secondary" type="datetime-local"/></TextField>
        <Checkbox isDisabled={busy} isSelected={rights.legalHold} onChange={legalHold=>{setRights({...rights,legalHold});setSaved(false);}}>
          <Checkbox.Content><Checkbox.Control><Checkbox.Indicator/></Checkbox.Control><Label>{t.assetLegalHold}</Label></Checkbox.Content>
        </Checkbox>
        <Button size="sm" isDisabled={busy||Boolean(expiry&&!Number.isFinite(Date.parse(expiry)))} onPress={()=>void save()}>{t.save}</Button>
      </>}
      {saved&&<p role="status">{t.assetRightsSaved}</p>}
    </div>}
  </details>;
}
