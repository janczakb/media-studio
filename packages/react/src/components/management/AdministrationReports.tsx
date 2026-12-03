import {Alert, Button, Card, Chip, Drawer, Form, Input, Label, Meter, Modal, Switch, Table, TextField} from '@heroui/react';
import {useEffect, useId, useRef, useState, type ComponentProps, type FormEvent, type ReactNode} from 'react';
import type {AdministrationAccess, AdministrationAccessKind, AdministrationAiOperation, AdministrationAiUsage, AdministrationReports, AdministrationTransport, CursorPage} from '../../management-contracts';
import {TableEmptyState} from '../TableEmptyState';
import {errorText, formatBytes} from '../../ui';
import {CursorFooter, DateText, ListState, ManagementSelect, useCursorPage, useManagementMessages} from './shared';

import type {AdministrationLocation} from './administration-location';

export function AdministrationDetails({portal,title,close,children}:{portal:HTMLElement;title:string;close:()=>void;children:ReactNode}) {
  const titleId = useId();
  return <Drawer><Drawer.Backdrop isOpen onOpenChange={open=>{if(!open)close();}} UNSTABLE_portalContainer={portal}>
    <Drawer.Content placement={portal.closest('[dir="rtl"]')?'left':'right'}><Drawer.Dialog aria-labelledby={titleId}>
      <Drawer.CloseTrigger/><Drawer.Header><Drawer.Heading id={titleId}>{title}</Drawer.Heading></Drawer.Header>
      <Drawer.Body className="fms-administration-details">{children}</Drawer.Body>
    </Drawer.Dialog></Drawer.Content>
  </Drawer.Backdrop></Drawer>;
}

type Props = {transport:AdministrationTransport; locale:string; portal:HTMLElement};

export function AdministrationTable({label,caption,compact,children}: {
  label:string;caption?:string;compact?:boolean;children:ReactNode;
}) {
  return <Table variant="primary" className="fms-administration-table" data-compact={compact || undefined}>
    {caption&&<h3 className="fms-administration-table-caption">{caption}</h3>}
    <Table.ScrollContainer tabIndex={0}>
      <Table.Content aria-label={label}>{children}</Table.Content>
    </Table.ScrollContainer>
  </Table>;
}

export function AdministrationFilter(props:ComponentProps<typeof ManagementSelect>) {
  return <div className="fms-administration-control"><span aria-hidden="true">{props.label}</span><ManagementSelect {...props}/></div>;
}

export function AdministrationReport<K extends keyof AdministrationReports>({report,transport,locale,storagePermission}: Props & {report:K;storagePermission?:boolean}) {
  const t = useManagementMessages();
  const [result,setResult] = useState<AdministrationReports[K]|null>(null);
  const [error,setError] = useState('');
  const [attempt,setAttempt] = useState(0);
  const refresh = () => setAttempt(value => value + 1);
  useEffect(() => {
    const controller = new AbortController();
    setError('');
    void transport.report?.(report,controller.signal).then(data => {
      if (!controller.signal.aborted) setResult(data);
    }).catch(reason => {
      if (!controller.signal.aborted) setError(errorText(reason));
    });
    return () => controller.abort();
  }, [report,transport,attempt]);
  if (!result) return <ListState t={t} available={!!transport.report} pending={!error&&!!transport.report} error={error} retry={refresh} empty={t.adminEmpty}/>;
  return <div className="fms-administration-content">
    {error&&<Alert status="warning"><Alert.Indicator/><Alert.Content><Alert.Description>{error}</Alert.Description></Alert.Content></Alert>}
    <div className="fms-administration-toolbar"><h2>{report==='health'?t.adminHealth:report==='storage'?t.adminStorage:t.adminAI}</h2>
      <Button size="sm" variant="secondary" onPress={refresh}>{t.refresh}</Button></div>
    {report==='storage'&&storagePermission&&transport.checkStorage&&<StorageCheckForm transport={transport} refresh={refresh}/>}
    {report==='health' ? <SystemHealth data={result as AdministrationReports['health']} locale={locale}/>
      : report==='storage' ? <StorageReport data={result as AdministrationReports['storage']} locale={locale}/>
      : <AIReport data={result as AdministrationReports['ai']} locale={locale}/>}
  </div>;
}

function SystemHealth({data,locale}:{data:AdministrationReports['health'];locale:string}) {
  const t = useManagementMessages();
  const recent = data.schedulerHeartbeat && Date.now()-Date.parse(data.schedulerHeartbeat)<180_000;
  const statuses = {reachable:t.adminReachable,unavailable:t.adminUnavailable,unverified:t.adminUnverified,disabled:t.adminDisabled,stale:t.adminStale};
  const stale = Boolean(data.probes && Date.now()-Date.parse(data.probes.checkedAt)>720_000);
  const services = [[t.adminQueueProbe,data.probes?.queue],[t.adminStorageProbe,data.probes?.storage],
    [t.adminSearch,data.probes?.search],[t.adminScanner,data.probes?.scanner],[t.adminCache,data.probes?.cache]] as const;
  return <div className="fms-administration-health-grid">
    <Card className="fms-administration-health-card">
    <Card.Header><Card.Title>{t.adminRuntime}</Card.Title></Card.Header>
    <dl className="fms-administration-services">
      <div><dt>{t.adminDatabase}</dt><dd><Chip size="sm" variant="soft" color="success">{t.adminReachable}</Chip></dd></div>
      <div><dt>{t.adminMissingMigrations}</dt><dd><Chip size="sm" variant="soft" color={data.missingMigrations.length===0?'success':'warning'}>{data.missingMigrations.length}</Chip></dd></div>
      <div><dt>{t.adminScheduler}</dt><dd><Chip size="sm" variant="soft" color={recent?'success':'warning'}>{data.schedulerHeartbeat?<DateText value={data.schedulerHeartbeat} locale={locale}/>:t.adminNoHeartbeat}</Chip></dd></div>
      <div><dt>{t.adminQueueDriver}</dt><dd>{data.queueDriver??'—'}</dd></div>
      <div><dt>{t.adminOldestJob}</dt><dd><DateText value={data.oldestQueuedAt} locale={locale}/></dd></div>
      <div><dt>{t.adminRestore}</dt><dd>{data.verifiedRestore?<><Chip size="sm" variant="soft" color={data.verifiedRestore.passed?'success':'danger'}>{data.verifiedRestore.passed?t.adminPassed:t.adminFailed}</Chip> <DateText value={data.verifiedRestore.verifiedAt} locale={locale}/></>:t.adminUnverified}</dd></div>
      <div><dt>{t.adminExpiredLeases}</dt><dd>{data.expiredLeases??'—'}</dd></div>
    </dl>
    {data.missingMigrations.length>0&&<ul className="fms-administration-migrations">
      {data.missingMigrations.map(name => <li key={name}><code>{name}</code></li>)}
    </ul>}
    </Card>
    <Card className="fms-administration-health-card"><Card.Header><Card.Title>{t.adminReachability}</Card.Title></Card.Header>
      <dl className="fms-administration-services">{services.map(([label,result])=>{
        const status = stale&&result&&result!=='disabled'?'stale':result??'unverified';
        return <div key={label}>
        <dt>{label}</dt><dd><Chip size="sm" variant="soft" color={status==='reachable'?'success':status==='unavailable'?'danger':status==='stale'?'warning':'default'}>{statuses[status]}</Chip></dd>
      </div>;})}</dl>
      {data.probes?.queues?.some(row=>row.workerEnabled&&(!row.worker||Date.now()-Date.parse(row.worker.checkedAt)>1_200_000))&&
        <p className="fms-management-muted">{t.adminWorkerHelp}</p>}
      {data.probes&&<p className="fms-management-muted">{t.adminSnapshot} <DateText value={data.probes.checkedAt} locale={locale}/></p>}
    </Card>
    {Boolean(data.probes?.disks?.length)&&<AdministrationTable label={t.adminDiskSamples} caption={t.adminDiskSamples} compact>
      <Table.Header><Table.Column isRowHeader>{t.adminStorage}</Table.Column><Table.Column>{t.adminReachability}</Table.Column></Table.Header>
      <Table.Body>{data.probes?.disks?.map(row=><Table.Row key={row.disk} id={row.disk}><Table.Cell>{row.disk}</Table.Cell>
        <Table.Cell>{statuses[stale?'stale':row.status]}</Table.Cell></Table.Row>)}</Table.Body>
    </AdministrationTable>}
    {Boolean(data.probes?.queues?.length)&&<AdministrationTable label={t.adminQueues} caption={t.adminQueues} compact>
      <Table.Header><Table.Column isRowHeader>{t.adminQueueDriver}</Table.Column><Table.Column>{t.adminReachability}</Table.Column>
        <Table.Column>{t.adminWorker}</Table.Column><Table.Column data-number>{t.adminQueueDepth}</Table.Column></Table.Header>
      <Table.Body>{data.probes?.queues?.map(row=>{
        const worker = row.worker && Date.now()-Date.parse(row.worker.checkedAt)<=1_200_000;
        return <Table.Row key={row.profile} id={row.profile}><Table.Cell>{row.queue}<small>{row.connection} · {row.profile}</small></Table.Cell>
          <Table.Cell>{statuses[stale?'stale':row.status]}</Table.Cell>
          <Table.Cell>{!row.workerEnabled?t.adminDisabled:worker?<><DateText value={row.worker!.checkedAt} locale={locale}/><small>{t.adminQueueDelay.replace('{seconds}',String(row.worker!.delaySeconds))}</small></>:row.worker?t.adminStale:t.adminUnverified}</Table.Cell>
          <Table.Cell data-number>{stale?'—':row.size??'—'}</Table.Cell></Table.Row>;
      })}</Table.Body>
    </AdministrationTable>}
  </div>;
}

function StorageCheckForm({transport,refresh}:{transport:AdministrationTransport;refresh:()=>void}) {
  const t = useManagementMessages();
  const [workspace,setWorkspace] = useState('');
  const [error,setError] = useState('');
  const [queued,setQueued] = useState(false);
  const [busy,setBusy] = useState(false);
  const request = useRef<AbortController|null>(null);
  useEffect(()=>()=>request.current?.abort(),[]);
  const submit = (event:FormEvent<HTMLFormElement>) => {
    event.preventDefault();
    if (!transport.checkStorage || request.current) return;
    const controller = new AbortController();
    request.current=controller;setBusy(true);setError('');setQueued(false);
    void transport.checkStorage(workspace.trim(),controller.signal).then(()=>{
      if(!controller.signal.aborted){setQueued(true);refresh();}
    }).catch(failure=>{
      if(!controller.signal.aborted)setError(errorText(failure));
    }).finally(()=>{
      if(!controller.signal.aborted){request.current=null;setBusy(false);}
    });
  };
  return <Card className="fms-administration-card fms-administration-storage-check">
    <Card.Header><Card.Title>{t.adminStartIntegrity}</Card.Title></Card.Header>
    <p>{t.adminIntegrityHint}</p>
    <Form onSubmit={submit}>
      <TextField value={workspace} onChange={setWorkspace} isDisabled={busy} isRequired>
        <Label>{t.adminWorkspaceId}</Label><Input variant="secondary" maxLength={26} minLength={26}/>
      </TextField>
      <Button type="submit" variant="secondary" isPending={busy}>{t.adminCheckStorage}</Button>
    </Form>
    {queued&&<p role="status">{t.adminIntegrityQueued}</p>}
    {error&&<Alert status="danger"><Alert.Indicator/><Alert.Content><Alert.Description>{error}</Alert.Description></Alert.Content></Alert>}
  </Card>;
}

function StorageReport({data,locale}:{data:AdministrationReports['storage'];locale:string}) {
  const t = useManagementMessages();
  const buckets = [[t.adminOriginals,data.originals],[t.adminVersions,data.versions],[t.adminRenditions,data.renditions],
    [t.trash,data.trash],[t.adminStaging,data.resumable]] as const;
  const total = buckets.reduce((sum,[,bytes])=>sum+bytes,0);
  return <><Card className="fms-administration-card">
    <Card.Header><Card.Title>{t.adminStorageRecorded}</Card.Title></Card.Header>
    <Card.Content>
    <strong className="fms-administration-total">{formatBytes(total,locale)}</strong>
    <dl className="fms-administration-bars">
      {buckets.map(([label,bytes]) => <div key={label}>
        <dt>{label}</dt><dd>{formatBytes(bytes,locale)}</dd>
        <Meter aria-label={label} size="sm" color="accent" minValue={0} maxValue={Math.max(total,1)} value={bytes}>
          <Meter.Track><Meter.Fill/></Meter.Track>
        </Meter>
      </div>)}
    </dl>
    </Card.Content>
  </Card>
    {Boolean(data.checks?.length)&&<AdministrationTable label={t.adminIntegrity} caption={t.adminIntegrity} compact>
      <Table.Header><Table.Column isRowHeader>{t.adminWorkspaceTab}</Table.Column><Table.Column>{t.adminAccessStatus}</Table.Column>
        <Table.Column data-number>{t.adminCheckedObjects}</Table.Column><Table.Column data-number>{t.adminMissingObjects}</Table.Column>
        <Table.Column data-number>{t.adminUnverified}</Table.Column><Table.Column data-number>{t.adminOrphanCandidates}</Table.Column>
        <Table.Column data-number>{t.adminListedBytes}</Table.Column><Table.Column>{t.adminSnapshot}</Table.Column></Table.Header>
      <Table.Body>{data.checks?.map(row=><Table.Row key={row.workspaceId} id={row.workspaceId}>
        <Table.Cell>{row.workspaceName}<small>{row.disk}</small></Table.Cell>
        <Table.Cell><Chip size="sm" variant="soft" color={row.phase==='complete'?'default':'accent'}>{row.retrying?t.adminStorageRetrying:row.phase==='complete'?t.adminCompleted:row.phase==='queued'?t.adminQueued:t.adminRunning}</Chip></Table.Cell>
        <Table.Cell data-number>{row.checked}</Table.Cell><Table.Cell data-number>{row.missing}</Table.Cell><Table.Cell data-number>{row.unableToVerify}</Table.Cell>
        <Table.Cell data-number>{row.orphanCandidates??'—'}</Table.Cell><Table.Cell data-number>{formatBytes(row.listedBytes,locale)}</Table.Cell>
        <Table.Cell data-date><DateText value={row.updatedAt} locale={locale}/></Table.Cell>
      </Table.Row>)}</Table.Body>
    </AdministrationTable>}
  </>;
}

function AIReport({data,locale}:{data:AdministrationReports['ai'];locale:string}) {
  const t = useManagementMessages();
  const number = new Intl.NumberFormat(locale);
  const values = [[t.adminAssistantRuns,data.assistant],[t.adminAnalyses,data.analysis],[t.adminExtraction,data.extraction]] as const;
  return <>
    <dl className="fms-administration-stats">{values.map(([label,count])=><Card key={label}><dt>{label}</dt>
      <dd>{count===null?'—':number.format(count)}</dd></Card>)}</dl>
    <AdministrationTable label={t.adminAssistantProviders} caption={t.adminAssistantProviders} compact>
      <Table.Header><Table.Column isRowHeader>{t.adminWorkspaceId}</Table.Column><Table.Column>{t.adminProvider}</Table.Column><Table.Column>{t.adminAssistantRuns}</Table.Column></Table.Header>
      <Table.Body renderEmptyState={()=><TableEmptyState kind="usage" label={t.adminEmpty}/>}>{data.assistantByProvider.map(row=><Table.Row id={row.workspaceId+':'+row.provider} key={row.workspaceId+':'+row.provider}>
        <Table.Cell>{row.workspaceId}</Table.Cell><Table.Cell>{row.provider}</Table.Cell><Table.Cell data-number>{number.format(row.count)}</Table.Cell></Table.Row>)}</Table.Body>
    </AdministrationTable>
  </>;
}

export function AdministrationSecurity({transport,portal,locale,canRevoke,locationState}: Props & {canRevoke:boolean;locationState:AdministrationLocation}) {
  const t = useManagementMessages();
  const [location,update] = locationState;
  const kind:AdministrationAccessKind = location.kind==='tokens'||location.kind==='devices'?location.kind:'links';
  const status: 'active'|'expired'|'revoked' = location.accessStatus==='revoked'||location.accessStatus==='expired'?location.accessStatus:'active';
  const [owner,setOwner] = useState(location.owner??'');
  const [workspace,setWorkspace] = useState(location.workspace??'');
  const expiring = location.expiring==='1';
  const usedWithin = location.used==='7'||location.used==='30'?location.used:'all';
  const [details,setDetails] = useState<AdministrationAccess|null>(null);
  const scopeNames:Record<string,string> = {read:t.adminScopeRead,write:t.adminScopeWrite,comment:t.adminScopeComment,upload:t.adminScopeUpload,download:t.adminScopeDownload};
  const allowedScopes = kind==='links'?['upload','download','comment']:kind==='tokens'?['write','read']:[];
  const scope = allowedScopes.includes(location.scope??'')?location.scope:undefined;
  const [selected,setSelected] = useState<AdministrationAccess|null>(null);
  const [reason,setReason] = useState('');
  const [error,setError] = useState('');
  const [busy,setBusy] = useState(false);
  const mutation = useRef<AbortController|null>(null);
  useEffect(()=>()=>mutation.current?.abort(),[]);
  const filters = {kind,status,scope,owner:location.owner,workspaceId:location.workspace,
    ...(status==='active'&&expiring?{expiring:true}:{}),
    ...(kind!=='devices'&&usedWithin!=='all'?{usedWithin}:{})};
  const usage = (row:AdministrationAccess) => row.lastUsedAt?<DateText value={row.lastUsedAt} locale={locale}/>:row.usageMeasured?t.adminNoUsage:t.adminNoMeasurement;
  const page = useCursorPage<AdministrationAccess,CursorPage<AdministrationAccess>>(
    transport.access?(cursor, signal)=>transport.access!(filters,cursor,signal):undefined,JSON.stringify(filters));
  const revoke = (event:FormEvent<HTMLFormElement>) => {
    event.preventDefault();
    if (!selected || !transport.revoke || !reason.trim() || mutation.current) return;
    const controller = new AbortController();
    mutation.current = controller;
    setBusy(true);
    setError('');
    void transport.revoke(kind,selected.id,reason.trim(),controller.signal).then(()=>{
      if (!controller.signal.aborted) {setSelected(null);page.refresh();}
    }).catch(reason => {
      if (!controller.signal.aborted) setError(errorText(reason));
    }).finally(()=>{
      if (!controller.signal.aborted) {mutation.current=null;setBusy(false);}
    });
  };
  return <>
    <h2 className="fms-administration-heading">{t.adminSecurity}</h2>
    <Form className="fms-management-filters fms-administration-filters" onSubmit={event=>{event.preventDefault();update({owner:owner.trim()||undefined,workspace:workspace.trim()||undefined});}}>
      <AdministrationFilter label={t.adminAccessType} value={kind} onChange={value=>update({kind:value,used:undefined,scope:undefined})}
        options={[[ 'links',t.adminPublicLinks],['tokens',t.adminApiTokens],['devices',t.adminDevices]]} portal={portal}/>
      <AdministrationFilter label={t.adminAccessStatus} value={status} onChange={value=>update({accessStatus:value,expiring:undefined})}
        options={[[ 'active',t.adminAccessActive],['expired',t.adminAccessExpired],['revoked',t.adminAccessRevoked]]} portal={portal}/>
      {allowedScopes.length>0&&<AdministrationFilter label={t.adminAccessScope} value={scope??'all'} onChange={value=>update({scope:value==='all'?undefined:value})}
        options={[[ 'all',t.adminAnyScope],...allowedScopes.map(key=>[key,key==='read'?t.adminScopeReadOnly:scopeNames[key]!] as const)]} portal={portal}/>}
      <TextField value={workspace} onChange={setWorkspace}><Label>{t.adminWorkspaceId}</Label><Input variant="secondary" maxLength={26}/></TextField>
      <TextField value={owner} onChange={setOwner}><Label>{t.adminOwnerId}</Label><Input variant="secondary" maxLength={191}/></TextField>
      {kind!=='devices'&&<AdministrationFilter label={t.adminLastUsed} value={usedWithin} onChange={value=>update({used:value==='all'?undefined:value})}
        options={[[ 'all',t.adminAnyUsage],['7',t.last7],['30',t.last30]]} portal={portal}/>}
      {status==='active'&&<Switch size="sm" isSelected={expiring} onChange={value=>update({expiring:value?'1':undefined})}><Switch.Content>
        <Switch.Control><Switch.Thumb/></Switch.Control><Label>{t.adminExpiring}</Label>
      </Switch.Content></Switch>}
      <Button type="submit" variant="secondary">{t.adminFilter}</Button>
      <Button variant="tertiary" onPress={()=>{setOwner('');setWorkspace('');update({tab:'security'},true);}}>{t.adminClearFilters}</Button>
    </Form>
    {!page.data?.items.length ? <ListState t={t} {...page} retry={page.refresh} empty={t.adminEmpty}/> : <>
      <AdministrationTable label={t.adminSecurity}>
        <Table.Header><Table.Column isRowHeader>{t.name}</Table.Column><Table.Column>{t.adminOwnerId}</Table.Column><Table.Column>{t.expires}</Table.Column>
          <Table.Column>{t.adminLastUsed}</Table.Column>{canRevoke&&status==='active'&&<Table.Column data-action>{t.adminOperation}</Table.Column>}</Table.Header>
        <Table.Body>{page.data.items.map(row=><Table.Row id={row.id} key={row.id} onAction={()=>setDetails(row)}><Table.Cell><Button size="sm" variant="tertiary" className="fms-administration-row-link" onPress={()=>setDetails(row)}>{row.label}</Button><small>{row.workspaceId}</small></Table.Cell>
          <Table.Cell>{row.ownerId}</Table.Cell><Table.Cell data-date><DateText value={row.expiresAt} locale={locale}/></Table.Cell><Table.Cell data-date>{usage(row)}</Table.Cell>
          {canRevoke&&status==='active'&&<Table.Cell data-action><Button size="sm" variant="tertiary" onPress={()=>{setReason('');setError('');setSelected(row);}}>{t.revoke}</Button></Table.Cell>}</Table.Row>)}</Table.Body>
      </AdministrationTable>
      {page.error&&<p className="fms-administration-note" role="status">{page.error}</p>}
      <CursorFooter t={t} busy={page.pending} previous={page.data.previousCursor??null} next={page.data.nextCursor} onPage={page.setCursor} refresh={page.refresh} pageNumber={page.pageNumber}/>
    </>}
    {details&&<AdministrationDetails portal={portal} title={details.label} close={()=>setDetails(null)}>
      <dl className="fms-administration-services">
        <div><dt>{t.adminWorkspaceId}</dt><dd>{details.workspaceId}</dd></div>
        <div><dt>{t.adminOwnerId}</dt><dd>{details.ownerId}</dd></div>
        <div><dt>{t.expires}</dt><dd><DateText value={details.expiresAt} locale={locale}/></dd></div>
        <div><dt>{t.adminLastUsed}</dt><dd>{usage(details)}</dd></div>
        {details.revokedAt&&<div><dt>{t.adminAccessRevoked}</dt><dd><DateText value={details.revokedAt} locale={locale}/></dd></div>}
        {details.scopes?.length&&<div><dt>{t.adminAccessScope}</dt><dd className="fms-administration-scopes">{details.scopes.map(item=><Chip key={item} size="sm" variant="soft">{scopeNames[item]??item}</Chip>)}</dd></div>}
      </dl>
      {canRevoke&&status==='active'&&<Button variant="danger-soft" onPress={()=>{setDetails(null);setReason('');setError('');setSelected(details);}}>{t.revoke}</Button>}
    </AdministrationDetails>}
    {selected&&<Modal><Modal.Backdrop isOpen isDismissable={!busy} isKeyboardDismissDisabled={busy} onOpenChange={open=>{if(!open&&!busy)setSelected(null);}} UNSTABLE_portalContainer={portal}>
      <Modal.Container size="sm" placement="center"><Modal.Dialog className="fms-management-dialog">
        <Modal.Header><Modal.Heading>{t.adminRevokeTitle}</Modal.Heading><p>{selected.label}</p></Modal.Header>
        <Form className="fms-share-form" onSubmit={revoke}><Modal.Body>
          <TextField isRequired value={reason} onChange={setReason} isDisabled={busy}><Label>{t.adminReason}</Label><Input variant="secondary" maxLength={240}/></TextField>
          {error&&<Alert status="danger"><Alert.Indicator/><Alert.Content><Alert.Description>{error}</Alert.Description></Alert.Content></Alert>}
        </Modal.Body><Modal.Footer>
          <Button variant="tertiary" isDisabled={busy} onPress={()=>setSelected(null)}>{t.cancel}</Button>
          <Button variant="danger" type="submit" isDisabled={!reason.trim()||busy}>{t.revoke}</Button>
        </Modal.Footer></Form>
      </Modal.Dialog></Modal.Container>
    </Modal.Backdrop></Modal>}
  </>;
}

export function AdministrationAiUsageView({transport,portal,locale,locationState}:Props & {locationState:AdministrationLocation}) {
  const t = useManagementMessages();
  const [location,update] = locationState;
  const [workspace,setWorkspace] = useState(location.workspace??'');
  const operations = {assistant:t.adminAssistantRuns,ocr:t.adminOcr,image_analysis:t.adminImageAnalysis,video_analysis:t.adminVideoAnalysis};
  const operation = Object.hasOwn(operations,location.operation??'')?location.operation as AdministrationAiOperation:undefined;
  const filters = {days:location.days==='7'?'7':'30',workspaceId:location.workspace,operation};
  const page = useCursorPage<AdministrationAiUsage,CursorPage<AdministrationAiUsage>>(
    transport.aiUsage?(cursor,signal)=>transport.aiUsage!(filters,cursor,signal):undefined,JSON.stringify(filters));
  const number = new Intl.NumberFormat(locale);
  const duration = new Intl.NumberFormat(locale,{style:'unit',unit:'millisecond',unitDisplay:'short'});
  return <>
    <h2 className="fms-administration-heading">{t.adminAI}</h2>
    <Form className="fms-management-filters fms-administration-filters" onSubmit={event=>{event.preventDefault();update({workspace:workspace.trim()||undefined});}}>
      <AdministrationFilter label={t.adminRange} value={filters.days} options={[[ '7',t.last7],['30',t.last30]]} portal={portal} onChange={days=>update({days})}/>
      <AdministrationFilter label={t.adminOperation} value={operation??'all'} options={[[ 'all',t.adminAllOperations],...Object.entries(operations)]} portal={portal} onChange={value=>update({operation:value==='all'?undefined:value})}/>
      <TextField value={workspace} onChange={setWorkspace}><Label>{t.adminWorkspaceId}</Label><Input variant="secondary" maxLength={26}/></TextField>
      <Button type="submit" variant="secondary">{t.adminFilter}</Button>
      <Button variant="tertiary" onPress={()=>{setWorkspace('');update({tab:'ai'},true);}}>{t.adminClearFilters}</Button>
    </Form>
    <p className="fms-administration-note">{t.adminAiMetricScope}</p>
    {!page.data?.items.length ? <ListState t={t} {...page} retry={page.refresh} empty={t.adminEmpty}/> : <>
      <AdministrationTable label={t.adminAI}>
        <Table.Header><Table.Column isRowHeader>{t.adminWorkspaceTab}</Table.Column><Table.Column>{t.adminOperation}</Table.Column>
          <Table.Column>{t.adminProvider}</Table.Column><Table.Column data-number>{t.adminStarted}</Table.Column>
          <Table.Column data-number>{t.adminCompleted}</Table.Column><Table.Column data-number>{t.adminFailed}</Table.Column>
          <Table.Column data-number>{t.adminAverageDuration}</Table.Column><Table.Column data-number>{t.adminTokens}</Table.Column><Table.Column data-number>{t.adminCostEstimate}</Table.Column><Table.Column data-number>{t.adminAiBudget}</Table.Column></Table.Header>
        <Table.Body>{page.data.items.map(row=><Table.Row key={row.id} id={row.id}>
          <Table.Cell>{row.workspaceName}<small>{row.workspaceId}</small></Table.Cell><Table.Cell>{operations[row.operation]}</Table.Cell>
          <Table.Cell>{row.provider}{row.model&&<small>{row.model}</small>}</Table.Cell>
          <Table.Cell data-number>{number.format(row.started)}</Table.Cell><Table.Cell data-number>{number.format(row.completed)}</Table.Cell>
          <Table.Cell data-number>{number.format(row.failed)}</Table.Cell><Table.Cell data-number>{row.averageMs===null?'—':duration.format(row.averageMs)}</Table.Cell>
          <Table.Cell data-number>{row.inputTokens===null||row.outputTokens===null?'—':<>{number.format(row.inputTokens)} / {number.format(row.outputTokens)}<small>{t.adminMeasuredCalls.replace('{count}',number.format(row.measured))}</small></>}</Table.Cell>
          <Table.Cell data-number>{row.costEstimate?new Intl.NumberFormat(locale,{style:'currency',currency:row.costEstimate.currency,maximumFractionDigits:6}).format(row.costEstimate.amount):t.adminUnverified}</Table.Cell>
          <Table.Cell data-number>{row.budget?<Chip size="sm" variant="soft" color={row.budget.warning?'warning':'default'}>{number.format(row.budget.consumed)} / {number.format(row.budget.limit)}</Chip>:'—'}</Table.Cell>
        </Table.Row>)}</Table.Body>
      </AdministrationTable>
      {page.error&&<p className="fms-administration-note" role="status">{page.error}</p>}
      <CursorFooter t={t} busy={page.pending} previous={page.data.previousCursor??null} next={page.data.nextCursor} onPage={page.setCursor} refresh={page.refresh} pageNumber={page.pageNumber}/>
    </>}
  </>;
}
