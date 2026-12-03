import {Alert, Button, Drawer, Form, Input, Label, ProgressBar, TextField} from '@heroui/react';
import {useEffect, useId, useRef, useState} from 'react';
import type {AdministrationBatchPreview, AdministrationRenditionBatch, AdministrationTransport} from '../../management-contracts';
import {errorText} from '../../ui';
import {useManagementMessages} from './shared';

export function AdministrationBatches({transport,portal,close,initialWorkspace}:{
  transport:AdministrationTransport;portal:HTMLElement;close:()=>void;initialWorkspace:string;
}) {
  const t = useManagementMessages();
  const titleId = useId();
  const [workspace,setWorkspace] = useState(initialWorkspace);
  const [limit,setLimit] = useState('50');
  const [preview,setPreview] = useState<(AdministrationBatchPreview & {workspaceId:string;limit:number;requestId:string})|null>(null);
  const [batches,setBatches] = useState<AdministrationRenditionBatch[]>([]);
  const [error,setError] = useState('');
  const [busy,setBusy] = useState(false);
  const request = useRef<AbortController|null>(null);
  const active = batches.some(row=>row.state==='running');
  useEffect(()=>{
    const controller = new AbortController();
    let pending = false;
    const refresh = () => {
      if (!transport.batches || controller.signal.aborted || document.hidden || pending) return;
      pending = true;
      void transport.batches(controller.signal).then(result=>{
        if (!controller.signal.aborted) setBatches(result);
      }).catch(failure=>{if(!controller.signal.aborted)setError(errorText(failure));})
        .finally(() => {pending = false;});
    };
    refresh();
    const timer = active ? window.setInterval(refresh,10_000) : undefined;
    if (active) document.addEventListener('visibilitychange',refresh);
    return ()=>{
      controller.abort();
      window.clearInterval(timer);
      document.removeEventListener('visibilitychange',refresh);
    };
  },[active,transport]);
  useEffect(()=>()=>request.current?.abort(),[]);
  const run = (action:(signal:AbortSignal)=>Promise<void>) => {
    if(request.current) return;
    const controller = new AbortController();
    request.current=controller;setBusy(true);setError('');
    void action(controller.signal).catch(failure=>{
      if(!controller.signal.aborted)setError(errorText(failure));
    }).finally(()=>{
      if(!controller.signal.aborted){request.current=null;setBusy(false);}
    });
  };
  return <Drawer><Drawer.Backdrop isOpen onOpenChange={open=>{if(!open&&!busy)close();}} isDismissable={!busy} isKeyboardDismissDisabled={busy} UNSTABLE_portalContainer={portal}>
    <Drawer.Content placement={portal.closest('[dir="rtl"]')?'left':'right'}><Drawer.Dialog aria-labelledby={titleId}>
      <Drawer.CloseTrigger isDisabled={busy}/><Drawer.Header><Drawer.Heading id={titleId}>{t.adminBatch}</Drawer.Heading></Drawer.Header>
      <Drawer.Body className="fms-administration-details">
        <p>{t.adminBatchHint}</p>
        <Form onSubmit={event=>{
          event.preventDefault();
          const workspaceId = workspace.trim(), count = Number(limit);
          setPreview(null);
          run(async signal=>{
            const result = await transport.previewBatch!(workspaceId,count,signal);
            if(!signal.aborted)setPreview({...result,workspaceId,limit:count,requestId:crypto.randomUUID()});
          });
        }}>
          <TextField value={workspace} isRequired onChange={value=>{setWorkspace(value);setPreview(null);}}><Label>{t.adminWorkspaceId}</Label><Input variant="secondary" maxLength={26} minLength={26}/></TextField>
          <TextField value={limit} isRequired onChange={value=>{setLimit(value);setPreview(null);}}><Label>{t.adminBatchLimit}</Label><Input variant="secondary" type="number" min={1} max={100}/></TextField>
          <Button type="submit" variant="secondary" isDisabled={busy}>{t.adminBatchPreview}</Button>
        </Form>
        {preview&&<>
          <p>{preview.workspace} · {t.adminBatchEligible.replace('{count}',String(preview.eligible))}</p>
          <ul>{preview.sample.map(row=><li key={row.id}>{row.name}</li>)}</ul>
          <Button isDisabled={busy||preview.eligible===0} variant="primary" onPress={()=>run(async signal=>{
            const result = await transport.createBatch!({workspaceId:preview.workspaceId,limit:preview.limit,fingerprint:preview.fingerprint,requestId:preview.requestId},signal);
            if(!signal.aborted){setBatches(current=>[result,...current.filter(item=>item.id!==result.id)].slice(0,10));setPreview(null);}
          })}>{t.adminBatchStart}</Button>
        </>}
        {error&&<Alert status="danger"><Alert.Indicator/><Alert.Content><Alert.Description>{error}</Alert.Description></Alert.Content></Alert>}
        {batches.map(batch=><div key={batch.id} className="fms-administration-batch">
          <ProgressBar aria-label={t.adminBatchProgress} value={batch.completed+batch.failed+batch.skipped} maxValue={Math.max(batch.total,1)}>
            <Label>{batch.state==='blocked'?t.adminBatchBlocked:batch.state==='complete'?t.adminCompleted:t.adminRunning}</Label>
            <ProgressBar.Output/><ProgressBar.Track><ProgressBar.Fill/></ProgressBar.Track>
          </ProgressBar>
          <small>{t.adminBatchResult.replace('{completed}',String(batch.completed)).replace('{failed}',String(batch.failed)).replace('{skipped}',String(batch.skipped))}</small>
          <small>{batch.id}</small>
        </div>)}
      </Drawer.Body>
    </Drawer.Dialog></Drawer.Content>
  </Drawer.Backdrop></Drawer>;
}
