import {Button,Disclosure,Label,Spinner,Switch,TextArea,TextField} from '@heroui/react';
import {Shield01Icon} from '@hugeicons/core-free-icons';
import {useEffect,useRef,useState} from 'react';
import type {AssetRights,StudioTransport} from '../../contracts';
import {errorText,Icon} from '../../ui';
import {DateTimePicker} from '../management/DateTimePicker';
import {useManagementMessages} from '../management/shared';

export function AssetRightsPanel({workspace,entry,transport,portal,onSaved}:{
  workspace:string;entry:string;transport:StudioTransport;portal:HTMLElement;onSaved:(revision:number)=>void;
}) {
  const t=useManagementMessages();
  const [activated,setActivated]=useState(false);
  const [rights,setRights]=useState<AssetRights|null>(null);
  const [license,setLicense]=useState('');
  const [expiry,setExpiry]=useState<string|null>(null);
  const [legalHold,setLegalHold]=useState(false);
  const [error,setError]=useState('');
  const [busy,setBusy]=useState(false);
  const [saved,setSaved]=useState(false);
  const [attempt,retry]=useState(0);
  const mutation=useRef<AbortController|null>(null);

  useEffect(()=>{
    if(!activated||!transport.assetRights)return;
    const controller=new AbortController();
    setRights(null);setError('');setSaved(false);
    void transport.assetRights(workspace,entry,controller.signal).then(value=>{
      if(!controller.signal.aborted){
        setRights(value);setLicense(value.license??'');setExpiry(value.expiresAt);setLegalHold(value.legalHold);
      }
    }).catch(reason=>{if(!controller.signal.aborted)setError(errorText(reason));});
    return ()=>controller.abort();
  },[activated,transport,workspace,entry,attempt]);
  useEffect(()=>()=>mutation.current?.abort(),[workspace,entry,transport]);

  const terms=license.trim()||null;
  const dirty=rights!==null&&(terms!==rights.license||expiry!==rights.expiresAt||legalHold!==rights.legalHold);

  const save=async()=>{
    if(!rights||!dirty||!transport.updateAssetRights||mutation.current)return;
    const controller=new AbortController();
    mutation.current=controller;setBusy(true);setError('');setSaved(false);
    try{
      const updated=await transport.updateAssetRights(workspace,entry,{
        revision:rights.revision, license:terms, legalHold, expiresAt:expiry,
      },controller.signal);
      if(!controller.signal.aborted){
        setRights(updated);setLicense(updated.license??'');setExpiry(updated.expiresAt);setSaved(true);onSaved(updated.revision);
      }
    }catch(reason){if(!controller.signal.aborted)setError(errorText(reason));}
    finally{if(mutation.current===controller)mutation.current=null;if(!controller.signal.aborted)setBusy(false);}
  };

  return <Disclosure className="fms-asset-rights" onExpandedChange={expanded=>{if(expanded)setActivated(true);}}>
    <Disclosure.Heading>
      <Disclosure.Trigger className="fms-asset-rights-trigger">
        <span className="fms-asset-rights-icon"><Icon icon={Shield01Icon} size={18}/></span>
        <span>{t.assetRights}</span>
        <Disclosure.Indicator/>
      </Disclosure.Trigger>
    </Disclosure.Heading>
    <Disclosure.Content><Disclosure.Body className="fms-asset-rights-body">
      {!rights&&!error&&<Spinner size="sm" aria-label={t.loading}/>}
      {error&&<div role="alert" className="fms-error">{error} {!rights&&<Button size="sm" variant="tertiary" onPress={()=>retry(value=>value+1)}>{t.retry}</Button>}</div>}
      {rights&&<form className="fms-asset-rights-form" onSubmit={event=>{event.preventDefault();void save();}}>
        <TextField value={license} isDisabled={busy} onChange={value=>{setLicense(value);setSaved(false);}}>
          <Label>{t.assetLicense}</Label>
          <TextArea variant="secondary" rows={2} maxLength={500}/>
        </TextField>
        <DateTimePicker label={t.assetRightsExpiry} description={t.assetRightsExpiryHint} value={expiry}
          disabled={busy} portal={portal} onChange={value=>{setExpiry(value);setSaved(false);}}/>
        <Switch size="sm" isDisabled={busy} isSelected={legalHold} onChange={value=>{setLegalHold(value);setSaved(false);}}>
          <Switch.Content className="fms-asset-rights-hold">
            <Label>{t.assetLegalHold}</Label>
            <Switch.Control><Switch.Thumb/></Switch.Control>
          </Switch.Content>
        </Switch>
        <div className="fms-asset-rights-actions">
          {saved&&<p role="status">{t.assetRightsSaved}</p>}
          <Button type="submit" size="sm" variant="secondary" isPending={busy} isDisabled={!dirty}>{t.save}</Button>
        </div>
      </form>}
    </Disclosure.Body></Disclosure.Content>
  </Disclosure>;
}
