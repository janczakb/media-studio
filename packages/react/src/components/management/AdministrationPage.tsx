import {Alert, Button, Card, Chip, Form, Input, Label, Spinner, Table, TextField} from '@heroui/react';
import {Analytics01Icon, Database01Icon, File01Icon, Link01Icon, WorkIcon} from '@hugeicons/core-free-icons';
import {useEffect, useRef, useState, type FormEvent} from 'react';
import type {AdministrationCapabilities, AdministrationEvent, AdministrationEventDetails, AdministrationTrend, AdministrationJob, AdministrationJobState, AdministrationOverview, AdministrationTransport, AdministrationWorkspace, CursorPage} from '../../management-contracts';
import {Icon, errorText, formatBytes} from '../../ui';
import {AdministrationAiUsageView, AdministrationDetails, AdministrationFilter, AdministrationReport, AdministrationSecurity, AdministrationTable} from './AdministrationReports';
import {CursorFooter, DateText, ListState, ManagementTabs, PageFrame, useCursorPage, useManagementMessages} from './shared';

import {AdministrationBatches} from './AdministrationBatches';
import {useAdministrationLocation, type AdministrationLocation} from './administration-location';

type Props = {transport: AdministrationTransport; portal: HTMLElement; locale: string};
type LogFilters = {stream: 'all'|'governance'|'files'};

export function AdministrationPage({transport, portal, locale}: Props) {
  const t = useManagementMessages();
  const [location, updateLocation] = useAdministrationLocation();
  const tab = location.tab || 'overview';
  const setTab = (next:string) => updateLocation({tab:next},true);
  const [capabilities,setCapabilities] = useState<AdministrationCapabilities|null>(null);
  useEffect(()=>{
    if (!transport.capabilities) return;
    const controller = new AbortController();
    void transport.capabilities(controller.signal).then(result=>{
      if (!controller.signal.aborted) setCapabilities(result);
    }).catch(()=>{});
    return () => controller.abort();
  },[transport]);
  const [overview, setOverview] = useState<AdministrationOverview|null>(null);
  const [error,setError] = useState('');
  const [attempt,setAttempt] = useState(0);
  const retry = () => setAttempt(value => value + 1);
  useEffect(() => {
    const controller = new AbortController();
    setError('');
    void transport.overview(controller.signal).then(result => {
      if (!controller.signal.aborted) {setOverview(result);setError('');if(!transport.capabilities)setCapabilities(result);}
    }).catch(reason => {
      if (!controller.signal.aborted) {
        setError(errorText(reason));
      }
    });
    return () => controller.abort();
  }, [transport, attempt]);

  const tabs = [['overview',t.adminOverview], ...(transport.report?[['health',t.adminHealth]]:[]),
    ['jobs',t.adminProcessing], ['workspaces',t.adminWorkspaceTab]] as [string,string][];
  if (transport.report) tabs.push(['storage',t.adminStorage]);
  if ((capabilities??overview)?.canViewSecurity&&transport.access) tabs.push(['security',t.adminSecurity]);
  if (transport.report) tabs.push(['ai',t.adminAI]);
  if ((capabilities??overview)?.canViewActivity) tabs.push(['activity',t.adminActivity]);
  const access = capabilities ?? overview;
  const selectedTab = tabs.some(([id])=>id===tab) ? tab : 'overview';
  const locationState = [location,updateLocation] as const;
  return <PageFrame title={t.adminTitle} hint={t.adminHint} className="fms-administration">
    <div className="fms-management-tabs"><ManagementTabs label={t.adminTitle} value={selectedTab} options={tabs} onChange={setTab}/></div>
    {selectedTab === 'workspaces' ? <AdministrationWorkspaces transport={transport} locale={locale} portal={portal} locationState={locationState} canManage={Boolean(access?.canManageLimits)} canViewSecurity={Boolean(access?.canViewSecurity)}
          openLog={access?.canViewActivity ? id => updateLocation({tab:'activity',workspace:id},true) : undefined}/>
      : selectedTab === 'jobs' ? <AdministrationJobs transport={transport} portal={portal} locale={locale} locationState={locationState} canRetry={Boolean(access?.canRetryRenditions)}/>
      : selectedTab === 'security' && access?.canViewSecurity ? <AdministrationSecurity transport={transport} portal={portal} locale={locale} locationState={locationState} canRevoke={Boolean(access.canRevokeAccess&&transport.revoke)}/>
      : selectedTab === 'ai' && transport.aiUsage ? <AdministrationAiUsageView transport={transport} locale={locale} portal={portal} locationState={locationState}/>
      : selectedTab === 'health' || selectedTab === 'storage' || selectedTab === 'ai' ? <AdministrationReport key={selectedTab} report={selectedTab} storagePermission={Boolean(access?.canCheckStorage)} transport={transport} portal={portal} locale={locale}/>
      : selectedTab === 'activity' && access?.canViewActivity ? <AdministrationLog transport={transport} portal={portal} locale={locale} locationState={locationState} canExport={Boolean(access.canExportAudit)}/>
      : overview ? <Overview overview={overview} locale={locale} retry={retry} portal={portal} transport={transport} locationState={locationState} openJobs={state=>updateLocation({tab:'jobs',kind:'renditions',state},true)}/>
      : <ListState t={t} available pending={!error} error={error} retry={retry} empty={t.adminEmpty}/>}
  </PageFrame>;
}

function Overview({overview, locale, retry, openJobs,transport,portal,locationState}: Props & {overview:AdministrationOverview;retry:()=>void;openJobs:(state:AdministrationJobState)=>void;locationState:AdministrationLocation}) {
  const t = useManagementMessages();
  const number = new Intl.NumberFormat(locale);
  const stats = [
    [t.adminWorkspaces, number.format(overview.workspaces), WorkIcon],
    [t.adminFiles, number.format(overview.files), File01Icon],
    [t.adminManagedBytes, formatBytes(overview.managedBytes, locale), Database01Icon],
    [t.adminActiveLinks, number.format(overview.activeLinks), Link01Icon],
  ] as const;
  const recent = [
    [t.adminTenants, number.format(overview.tenants)],
    [t.adminFileEvents, overview.configuration.activity?number.format(overview.fileEvents24h):'—'],
    [t.adminGuestUploads, overview.configuration.activity?number.format(overview.guestUploads24h):'—'],
  ] as const;
  return <div className="fms-administration-content">
    {overview.jobs.failed>0&&<Alert status="warning" className="fms-administration-incident"><Alert.Indicator/><Alert.Content>
      <Alert.Title>{t.adminNeedsAttention}</Alert.Title>
      <Alert.Description>{t.adminFailedImpact.replace('{jobs}', number.format(overview.jobs.failed)).replace('{workspaces}', overview.failedWorkspaces===undefined?'—':number.format(overview.failedWorkspaces))}</Alert.Description>
    </Alert.Content><Button size="sm" variant="tertiary" onPress={()=>openJobs('failed')}>{t.adminViewJobs}</Button></Alert>}

    <div className="fms-administration-toolbar"><h2>{t.adminOverview}</h2><span>{t.adminSnapshot} <DateText value={overview.generatedAt} locale={locale}/></span>
      <Button size="sm" variant="secondary" onPress={retry}>{t.refresh}</Button></div>
    <dl className="fms-administration-stats fms-administration-overview-stats">{stats.map(([label,value,icon]) => <Card key={label}>
      <dt><span className="fms-administration-metric-icon"><Icon icon={icon} size={19}/></span>{label}</dt><dd>{value}</dd>
    </Card>)}</dl>
    <div className="fms-administration-overview-panels">
      <Card className="fms-administration-card">
        <Card.Header className="fms-administration-card-heading"><Icon icon={Analytics01Icon} size={19}/><Card.Title>{t.adminProcessing}</Card.Title>
          <Button size="sm" variant="tertiary" onPress={()=>openJobs('failed')}>{t.adminViewJobs}</Button></Card.Header>
        <dl className="fms-administration-summary">{([[t.adminQueued,overview.jobs.queued,'queued'],[t.adminRunning,overview.jobs.processing,'processing'],
          [t.adminFailed,overview.jobs.failed,'failed']] as const).map(([label,count,status])=><div key={label}>
          <dt><i data-status={status} aria-hidden="true"/>{label}</dt><dd>{number.format(count)}</dd></div>)}</dl>
      </Card>
      <Card className="fms-administration-card">
        <Card.Header className="fms-administration-card-heading"><Icon icon={WorkIcon} size={19}/><Card.Title>{t.adminLibraryActivity}</Card.Title></Card.Header>
        <dl className="fms-administration-summary">{recent.map(([label,value])=><div key={label}><dt>{label}</dt><dd>{value}</dd></div>)}</dl>
      </Card>
    </div>
    {transport.trends&&<AdministrationTrends transport={transport} portal={portal} locale={locale} locationState={locationState}/>}
  </div>;
}

function AdministrationTrends({transport,portal,locale,locationState}: Props & {locationState:AdministrationLocation}) {
  const t = useManagementMessages();
  const [location,update] = locationState;
  const [rows,setRows] = useState<AdministrationTrend[]|null>(null);
  const [error,setError] = useState('');
  const [pending,setPending] = useState(false);
  const days = location.days==='30'||location.days==='24h'?location.days:'7';
  useEffect(()=>{
    const controller = new AbortController();
    setPending(true);setError('');
    void transport.trends?.(days,controller.signal).then(result=>{
      if(!controller.signal.aborted)setRows(result);
    }).catch(failure=>{
      if(!controller.signal.aborted)setError(errorText(failure));
    }).finally(()=>{
      if(!controller.signal.aborted)setPending(false);
    });
    return ()=>controller.abort();
  },[days,transport]);
  const date = new Intl.DateTimeFormat(locale,{dateStyle:'medium',timeZone:'UTC'});
  const count = new Intl.NumberFormat(locale);
  const data = rows?.slice().reverse();
  return <section className="fms-administration-section">
    <div className="fms-administration-toolbar"><h2>{t.adminTrends}</h2>
      {pending&&<Spinner size="sm" aria-label={t.loading}/>}
      <AdministrationFilter label={t.adminRange} value={days} options={[[ '24h',t.adminLastDay],['7',t.last7],['30',t.last30]]} onChange={value=>update({days:value})} portal={portal}/>
    </div>
    {error&&<Alert status="warning"><Alert.Indicator/><Alert.Content><Alert.Description>{error}</Alert.Description></Alert.Content></Alert>}
    {data&&<AdministrationTable label={t.adminTrends} compact>
      <Table.Header><Table.Column isRowHeader>{t.date}</Table.Column><Table.Column data-number>{t.adminUploadsTrend}</Table.Column>
        <Table.Column data-number>{t.adminManagedBytes}</Table.Column><Table.Column data-number>{t.adminFailed}</Table.Column></Table.Header>
      <Table.Body>{data.map(row=><Table.Row key={row.at??row.day} id={row.at??row.day}>
        <Table.Cell>{row.at?<DateText value={row.at} locale={locale}/>:date.format(new Date(row.day+'T00:00:00Z'))}</Table.Cell><Table.Cell data-number>{row.uploads===null?'—':count.format(row.uploads)}</Table.Cell>
        <Table.Cell data-number>{formatBytes(row.managedBytes,locale)}</Table.Cell><Table.Cell data-number>{row.failedRenditions===null?'—':count.format(row.failedRenditions)}</Table.Cell>
      </Table.Row>)}</Table.Body>
    </AdministrationTable>}
  </section>;
}

function AdministrationWorkspaces({transport,locale,portal,openLog,locationState,canManage,canViewSecurity}: {
  locationState:AdministrationLocation;transport:AdministrationTransport;locale:string;portal:HTMLElement;canManage:boolean;canViewSecurity:boolean;openLog:((workspace:string)=>void)|undefined;
}) {
  const t = useManagementMessages();
  const [location,update] = locationState;
  const [search,setSearch] = useState(location.search??'');
  const [tenant,setTenant] = useState(location.tenant??'');
  const [owner,setOwner] = useState(location.owner??'');
  const [selected,setSelected] = useState<AdministrationWorkspace|null>(null);
  const number = new Intl.NumberFormat(locale,{style:'percent',maximumFractionDigits:0});
  const utilization = (row:AdministrationWorkspace) => row.limitBytes ? (row.managedBytes??0)/row.limitBytes : null;
  const filters = {search:location.search,tenant:location.tenant,owner:location.owner};
  const page = useCursorPage<AdministrationWorkspace,CursorPage<AdministrationWorkspace>>((cursor,signal)=>transport.workspaces(cursor,signal,filters),JSON.stringify(filters));
  return <>
    <h2 className="fms-administration-heading">{t.adminWorkspaceTab}</h2>
    <Form className="fms-management-filters fms-administration-filters" onSubmit={event=>{event.preventDefault();update({search:search.trim()||undefined,tenant:tenant.trim()||undefined,owner:owner.trim()||undefined});}}>
      <TextField value={search} onChange={setSearch}><Label>{t.adminWorkspaceName}</Label><Input variant="secondary" maxLength={120}/></TextField>
      <TextField value={tenant} onChange={setTenant}><Label>{t.adminTenant}</Label><Input variant="secondary" maxLength={191}/></TextField>
      <TextField value={owner} onChange={setOwner}><Label>{t.adminOwnerId}</Label><Input variant="secondary" maxLength={191}/></TextField>
      <Button type="submit" variant="secondary">{t.adminFilter}</Button>
      <Button variant="tertiary" onPress={()=>{setSearch('');setTenant('');setOwner('');update({tab:'workspaces'},true);}}>{t.adminClearFilters}</Button>
    </Form>
    {!page.data?.items.length ? <ListState t={t} {...page} retry={page.refresh} empty={t.adminEmpty}/> : <>
    <AdministrationTable label={t.adminWorkspaceTab}>
      <Table.Header><Table.Column isRowHeader>{t.name}</Table.Column><Table.Column>{t.adminTenant}</Table.Column><Table.Column>{t.adminOwnerId}</Table.Column>
        <Table.Column data-number>{t.adminFiles}</Table.Column><Table.Column data-number>{t.adminStorage}</Table.Column><Table.Column data-number>{t.adminUsages}</Table.Column>
        <Table.Column data-number>{t.adminLinks}</Table.Column><Table.Column data-number>{t.adminUploadsInProgress}</Table.Column>{openLog&&<Table.Column data-action>{t.adminActivity}</Table.Column>}</Table.Header>
      <Table.Body>{page.data.items.map(row => <Table.Row id={row.id} key={row.id} onAction={()=>setSelected(row)}><Table.Cell><Button size="sm" variant="tertiary" className="fms-administration-row-link" onPress={()=>setSelected(row)}>{row.name}</Button><small>{row.id}</small></Table.Cell>
        <Table.Cell>{row.tenantId ? <>{row.tenantType} · {row.tenantId}</> : '—'}</Table.Cell>
        <Table.Cell>{row.ownerId??'—'}</Table.Cell><Table.Cell data-number>{row.files??'—'}</Table.Cell><Table.Cell data-number>{formatBytes(row.managedBytes??null,locale)}{utilization(row)!==null&&
          <small><Chip size="sm" variant="soft" color={(utilization(row)??0)*100>=(row.warningPercent??100)?'warning':'default'}>{number.format(utilization(row)??0)}</Chip></small>}</Table.Cell><Table.Cell data-number>{row.usages??'—'}</Table.Cell>
        <Table.Cell data-number>{row.activeLinks??'—'}</Table.Cell><Table.Cell data-number>{row.runningUploads??'—'}</Table.Cell>
        {openLog&&<Table.Cell data-action><Button size="sm" variant="secondary" onPress={() => openLog(row.id)} aria-label={t.adminActivity+' · '+row.name}>{t.adminActivity}</Button></Table.Cell>}
      </Table.Row>)}</Table.Body>
    </AdministrationTable>
    {page.error&&<p className="fms-administration-note" role="status">{page.error}</p>}
    <CursorFooter t={t} busy={page.pending} previous={page.data.previousCursor??null} next={page.data.nextCursor} onPage={page.setCursor} refresh={page.refresh} pageNumber={page.pageNumber}/>
    </>}
    {selected&&<WorkspaceCapacityDetails key={selected.id} entry={page.data?.items.find(row=>row.id===selected.id)??selected}
      portal={portal} transport={transport} locale={locale} canManage={canManage} close={()=>setSelected(null)} refresh={page.refresh}
      openJobs={()=>update({tab:'jobs',workspace:selected.id,state:'failed'},true)}
      {...(canViewSecurity?{openAccess:()=>update({tab:'security',workspace:selected.id},true)}:{})}/> }
  </>;
}

function WorkspaceCapacityDetails({entry,portal,transport,locale,canManage,close,refresh,openJobs,openAccess}:Props & {
  entry:AdministrationWorkspace;canManage:boolean;close:()=>void;refresh:()=>void;openJobs:()=>void;openAccess?:()=>void;
}) {
  const t = useManagementMessages();
  const [limit,setLimit] = useState(entry.limitBytes?String(entry.limitBytes/1_048_576):'');
  const [warning,setWarning] = useState(String(entry.warningPercent??80));
  const [error,setError] = useState('');
  const [saved,setSaved] = useState(false);
  const [busy,setBusy] = useState(false);
  const request = useRef<AbortController|null>(null);
  useEffect(()=>()=>request.current?.abort(),[]);
  const save = (event:FormEvent<HTMLFormElement>) => {
    event.preventDefault();
    if (!transport.setWorkspaceLimits || request.current) return;
    const controller = new AbortController();
    request.current=controller;setBusy(true);setError('');setSaved(false);
    void transport.setWorkspaceLimits(entry.id,{limitMiB:limit?Number(limit):null,warningPercent:limit?Number(warning):null},controller.signal).then(()=>{
      if(!controller.signal.aborted){setSaved(true);refresh();}
    }).catch(failure=>{
      if(!controller.signal.aborted)setError(errorText(failure));
    }).finally(()=>{
      if(!controller.signal.aborted){request.current=null;setBusy(false);}
    });
  };
  return <AdministrationDetails portal={portal} title={entry.name} close={close}>
    <dl className="fms-administration-services">
      <div><dt>{t.adminWorkspaceId}</dt><dd>{entry.id}</dd></div>
      <div><dt>{t.adminStorage}</dt><dd>{formatBytes(entry.managedBytes??null,locale)}</dd></div>
      <div><dt>{t.adminCapacity}</dt><dd>{formatBytes(entry.limitBytes??null,locale)}</dd></div>
    </dl>
    <h3>{t.adminRetirementImpact}</h3>
    <dl className="fms-administration-services">
      <div><dt>{t.adminUsages}</dt><dd>{entry.usages??'—'}</dd></div>
      <div><dt>{t.adminActiveLinks}</dt><dd>{entry.activeLinks??'—'}</dd></div>
      <div><dt>{t.adminUploadsInProgress}</dt><dd>{entry.runningUploads??'—'}</dd></div>
    </dl>
    <div className="fms-administration-scopes">
      <Button size="sm" variant="secondary" onPress={openJobs}>{t.adminViewJobs}</Button>
      {openAccess&&<Button size="sm" variant="secondary" onPress={openAccess}>{t.adminSecurity}</Button>}
    </div>
    {canManage&&transport.setWorkspaceLimits&&<Form onSubmit={save}>
      <p>{t.adminCapacityHint}</p>
      <TextField value={limit} isDisabled={busy} onChange={setLimit}><Label>{t.adminLimitMiB}</Label><Input variant="secondary" type="number" min={1} max={100000000}/></TextField>
      <TextField value={warning} isDisabled={busy||!limit} isRequired={Boolean(limit)} onChange={setWarning}><Label>{t.adminWarningPercent}</Label><Input variant="secondary" type="number" min={1} max={100}/></TextField>
      <Button type="submit" variant="primary" isPending={busy}>{t.adminSaveLimits}</Button>
      {saved&&<p role="status">{t.adminLimitsSaved}</p>}
      {error&&<Alert status="danger"><Alert.Indicator/><Alert.Content><Alert.Description>{error}</Alert.Description></Alert.Content></Alert>}
    </Form>}
  </AdministrationDetails>;
}

function AdministrationJobs({transport, portal, locale, canRetry,locationState}: Props & {canRetry:boolean;locationState:AdministrationLocation}) {
  const t = useManagementMessages();
  const [location,update] = locationState;
  const labels = {failed:t.adminFailed,queued:t.adminQueued,processing:t.adminRunning,completed:t.adminCompleted};
  const state = Object.hasOwn(labels,location.state??'') ? location.state as AdministrationJobState : 'failed';
  const kind = location.kind==='extraction'?'extraction':'renditions';
  const [workspace,setWorkspace] = useState(location.workspace??'');
  const [failure,setFailure] = useState(location.failure??'');
  const [showBatches,setShowBatches] = useState(false);
  const [selected,setSelected] = useState<AdministrationJob|null>(null);
  const [accepted,setAccepted] = useState(false);
  const [observed,setObserved] = useState<AdministrationJob|null>(null);
  const selectedId = selected?.id;
  const detail = observed?.id===selectedId ? observed??selected : selected;
  const active = accepted || detail?.state==='queued' || detail?.state==='processing';
  useEffect(()=>{
    if(!selectedId||!transport.jobDetails)return;
    const controller = new AbortController();
    let pending = false;
    const update = () => {
      if (controller.signal.aborted || document.hidden || pending) return;
      pending = true;
      void transport.jobDetails!(kind,selectedId,controller.signal).then(result=>{
        if(!controller.signal.aborted){setObserved(result);setAccepted(false);}
      }).catch(failure=>{if(!controller.signal.aborted)setRetryError(errorText(failure));})
        .finally(() => {pending = false;});
    };
    update();
    const timer = active ? window.setInterval(update,8000) : undefined;
    if (active) document.addEventListener('visibilitychange',update);
    return ()=>{
      controller.abort();
      window.clearInterval(timer);
      document.removeEventListener('visibilitychange',update);
    };
  },[selectedId,kind,transport,active]);

  const [retrying,setRetrying] = useState<string|null>(null);
  const [retryError,setRetryError] = useState('');
  const retryRequest = useRef<AbortController|null>(null);
  useEffect(()=>()=>retryRequest.current?.abort(),[]);
  const filters={workspaceId:location.workspace,failure:location.failure};
  const page = useCursorPage<AdministrationJob,CursorPage<AdministrationJob>>((cursor,signal) => transport.jobs(state,cursor,signal,kind,filters), JSON.stringify([kind,state,filters]));
  const retry = (id:string) => {
    const action = kind==='extraction'?transport.retryExtraction:transport.retryRendition;
    if (retryRequest.current || !action) return;
    const request = new AbortController();
    retryRequest.current = request;
    setRetrying(id);
    setRetryError('');
    void action(id, request.signal).then(()=>{
      if (!request.signal.aborted) {setAccepted(true);page.refresh();}
    }).catch(reason=>{
      if (!request.signal.aborted) setRetryError(errorText(reason));
    }).finally(()=>{
      if (!request.signal.aborted) {retryRequest.current=null;setRetrying(null);}
    });
  };
  const showActions = canRetry && (kind==='extraction'?Boolean(transport.retryExtraction):Boolean(transport.retryRendition));
  return <>
    <div className="fms-administration-heading fms-administration-toolbar"><h2>{t.adminProcessing}</h2>
      {canRetry&&transport.previewBatch&&transport.createBatch&&<Button size="sm" variant="secondary" onPress={()=>setShowBatches(true)}>{t.adminBatch}</Button>}
    </div>
    {showBatches&&<AdministrationBatches transport={transport} portal={portal} close={()=>setShowBatches(false)} initialWorkspace={location.workspace??''}/>}
    <Form className="fms-management-filters fms-administration-filters" onSubmit={event=>{event.preventDefault();update({workspace:workspace.trim()||undefined,failure:failure.trim()||undefined});}}><AdministrationFilter label={t.adminJobType} value={kind}
      options={[[ 'renditions',t.adminRenditions],['extraction',t.adminExtraction]]} onChange={value=>{setFailure('');update({kind:value,failure:undefined});}} portal={portal}/>
      <AdministrationFilter label={t.adminJobStatus} value={state}
      options={Object.entries(labels)} onChange={value=>update({state:value})} portal={portal}/>
      <TextField value={workspace} onChange={setWorkspace}><Label>{t.adminWorkspaceId}</Label><Input variant="secondary" maxLength={26}/></TextField>
      <TextField value={failure} onChange={setFailure}><Label>{t.adminFailureCode}</Label><Input variant="secondary" maxLength={80}/></TextField>
      <Button type="submit" variant="secondary">{t.adminFilter}</Button>
      <Button variant="tertiary" onPress={()=>{setWorkspace('');setFailure('');update({tab:'jobs'},true);}}>{t.adminClearFilters}</Button>
    </Form>
    {retryError&&<Alert status="danger" className="fms-administration-error"><Alert.Indicator/><Alert.Content><Alert.Description>{retryError}</Alert.Description></Alert.Content></Alert>}
    {!page.data?.items.length ? <ListState t={t} {...page} retry={page.refresh} empty={t.adminEmpty}/> : <>
      <AdministrationTable label={t.adminProcessing}>
        <Table.Header><Table.Column isRowHeader>{t.adminPreset}</Table.Column><Table.Column>{t.adminWorkspaceTab}</Table.Column><Table.Column>{t.adminJobStatus}</Table.Column><Table.Column>{t.adminJobDetail}</Table.Column><Table.Column>{t.date}</Table.Column>
          {showActions&&<Table.Column data-action>{t.adminOperation}</Table.Column>}</Table.Header>
        <Table.Body>{page.data.items.map(row => <Table.Row id={row.id} key={row.id} onAction={()=>{setObserved(null);setRetryError('');setAccepted(false);setSelected(row);}}><Table.Cell>{row.preset??t.adminExtraction}{row.entryName&&<small>{row.entryName}</small>}</Table.Cell>
          <Table.Cell>{row.workspaceName??'—'}</Table.Cell><Table.Cell><Chip size="sm" variant="soft" color={row.state==='failed'?'danger':row.state==='processing'?'accent':'default'}>{labels[row.state]}</Chip></Table.Cell>
          <Table.Cell>{row.leaseExpired?t.adminLeaseExpired:row.failureCode?<code>{row.failureCode}</code>:'—'}</Table.Cell>
          <Table.Cell data-date><DateText value={row.occurredAt} locale={locale}/></Table.Cell>
          {showActions&&<Table.Cell data-action>{(row.state==='failed'||row.leaseExpired)&&<Button size="sm" variant="tertiary" isPending={retrying===row.id}
            isDisabled={retrying!==null||page.pending} onPress={()=>retry(row.id)}>{t.retry}</Button>}</Table.Cell>}</Table.Row>)}</Table.Body>
      </AdministrationTable>
      {page.error&&<p className="fms-administration-note" role="status">{page.error}</p>}
    <CursorFooter t={t} busy={page.pending} previous={page.data.previousCursor??null} next={page.data.nextCursor} onPage={page.setCursor} refresh={page.refresh} pageNumber={page.pageNumber}/>
    </>}
    {detail&&<AdministrationDetails portal={portal} title={detail.entryName??detail.preset??t.adminExtraction} close={()=>setSelected(null)}>
      <dl className="fms-administration-services">
        <div><dt>{t.adminWorkspaceTab}</dt><dd>{detail.workspaceName??'—'}</dd></div>
        <div><dt>{t.adminJobStatus}</dt><dd>{accepted?t.adminRetryAccepted:labels[detail.state]}</dd></div>
        <div><dt>{t.adminFailureCode}</dt><dd>{detail.failureCode??'—'}</dd></div>
        <div><dt>{t.adminAttempts}</dt><dd>{detail.attempts??'—'}</dd></div>
        <div><dt>{t.date}</dt><dd><DateText value={detail.occurredAt} locale={locale}/></dd></div>
        {detail.nativeState&&<div><dt>{t.adminRecordedState}</dt><dd><code>{detail.nativeState}</code></dd></div>}
      </dl>
      {detail.history&&detail.history.length>0&&<>
        <h3>{t.adminRetryHistory}</h3>
        <dl className="fms-administration-services">{detail.history.map(event=><div key={event.id}>
          <dt><DateText value={event.occurredAt} locale={locale}/></dt><dd>{event.failureCode??t.adminRetryAccepted}</dd>
        </div>)}</dl>
      </>}
      {retryError&&<Alert status="danger"><Alert.Indicator/><Alert.Content><Alert.Description>{retryError}</Alert.Description></Alert.Content></Alert>}
      {accepted&&<Button variant="secondary" onPress={()=>{setSelected(null);update({state:'queued',failure:undefined});}}>{t.adminQueued}</Button>}
      {!accepted&&showActions&&(detail.state==='failed'||detail.leaseExpired)&&<Button variant="secondary" isPending={retrying===detail.id} onPress={()=>retry(detail.id)}>{t.retry}</Button>}
    </AdministrationDetails>}
  </>;
}

function AdministrationLog({transport, portal, locale, locationState,canExport}: Props & {locationState:AdministrationLocation;canExport:boolean}) {
  const t = useManagementMessages();
  const [location,update] = locationState;
  const stream:LogFilters['stream'] = location.stream==='files'||location.stream==='governance'?location.stream:'all';
  const [workspaceId,setWorkspaceId] = useState(location.workspace??'');
  const [actorId,setActorId] = useState(location.actor??'');
  const [actorType,setActorType] = useState(location.actorType??'');
  const [selected,setSelected] = useState<AdministrationEvent|null>(null);
  const [details,setDetails] = useState<AdministrationEventDetails|null>(null);
  const [error,setError] = useState('');
  const [truncated,setTruncated] = useState(false);
  const [exporting,setExporting] = useState(false);
  const request = useRef<AbortController|null>(null);
  useEffect(()=>()=>request.current?.abort(),[]);
  useEffect(()=>{
    if(!selected||!canExport||(selected.stream??stream)!=='governance'||!transport.activityDetails)return;
    const controller = new AbortController();
    void transport.activityDetails(selected.id,controller.signal).then(result=>{
      if(!controller.signal.aborted)setDetails(result);
    }).catch(failure=>{if(!controller.signal.aborted)setError(errorText(failure));});
    return ()=>controller.abort();
  },[selected,stream,canExport,transport]);
  const [operation,setOperation] = useState(location.operation??'');
  const [after,setAfter] = useState(location.after??'');
  const [before,setBefore] = useState(location.before??'');
  const filters = {stream,workspaceId:location.workspace,actorId:location.actor,actorType:location.actorType,operation:location.operation,after:location.after,before:location.before};
  const page = useCursorPage<AdministrationEvent,CursorPage<AdministrationEvent>>((cursor,signal) => transport.activity(filters,cursor,signal), JSON.stringify(filters));
  const apply = (event:FormEvent<HTMLFormElement>) => {
    event.preventDefault();
    update({workspace:workspaceId.trim()||undefined,actor:actorId.trim()||undefined,actorType:actorType.trim()||undefined,operation:operation.trim()||undefined,after:after||undefined,before:before||undefined});
  };
  const download = () => {
    if(!transport.exportActivity||request.current)return;
    const controller = new AbortController();
    request.current = controller;setExporting(true);setError('');setTruncated(false);
    void transport.exportActivity(filters,controller.signal).then(result=>{
      if(controller.signal.aborted)return;
      setTruncated(result.truncated);
      const url = URL.createObjectURL(new Blob([JSON.stringify(result,null,2)],{type:'application/json'}));
      const link = document.createElement('a');
      link.href=url;link.download='studio-activity.json';link.click();
      window.setTimeout(()=>URL.revokeObjectURL(url),1000);
    }).catch(failure=>{if(!controller.signal.aborted)setError(errorText(failure));}).finally(()=>{
      if(!controller.signal.aborted){request.current=null;setExporting(false);}
    });
  };
  return <>
    <div className="fms-administration-heading fms-administration-toolbar"><h2>{t.adminActivity}</h2>
      {canExport&&transport.exportActivity&&<Button size="sm" variant="secondary" isPending={exporting} onPress={download}>{t.adminExportAudit}</Button>}
    </div>
    {truncated&&<p className="fms-administration-note" role="status">{t.adminExportTruncated}</p>}
    {error&&!selected&&<p className="fms-administration-note" role="alert">{error}</p>}
    <Form className="fms-management-filters fms-administration-filters" onSubmit={apply}>
      <AdministrationFilter label={t.adminLogType} value={stream} onChange={value=>update({stream:value})}
        options={[[ 'all',t.adminAllEvents],['governance',t.adminGovernance], ['files',t.adminFileActivity]]} portal={portal}/>
      <TextField value={workspaceId} onChange={setWorkspaceId}><Label>{t.adminWorkspaceId}</Label><Input variant="secondary" maxLength={26}/></TextField>
      <TextField value={actorId} onChange={setActorId}><Label>{t.adminActorId}</Label><Input variant="secondary" maxLength={191}/></TextField>
      <TextField value={actorType} onChange={setActorType}><Label>{t.adminActorType}</Label><Input variant="secondary" maxLength={64}/></TextField>
      <TextField value={operation} onChange={setOperation}><Label>{t.adminOperation}</Label><Input variant="secondary" maxLength={100}/></TextField>
      <TextField value={after} onChange={setAfter}><Label>{t.adminAfter}</Label><Input variant="secondary" type="date"/></TextField>
      <TextField value={before} onChange={setBefore}><Label>{t.adminBefore}</Label><Input variant="secondary" type="date" min={after||undefined}/></TextField>
      <Button type="submit" variant="secondary">{t.adminFilter}</Button>
      <Button variant="tertiary" onPress={()=>{setWorkspaceId('');setActorId('');setActorType('');setOperation('');setAfter('');setBefore('');update({tab:'activity'},true);}}>{t.adminClearFilters}</Button>
    </Form>
    {!page.data?.items.length ? <ListState t={t} {...page} retry={page.refresh} empty={t.adminEmpty}/> : <>
      <AdministrationTable label={t.adminActivity}>
        <Table.Header><Table.Column isRowHeader>{t.adminOperation}</Table.Column><Table.Column>{t.actor}</Table.Column><Table.Column>{t.adminWorkspaceId}</Table.Column><Table.Column>{t.date}</Table.Column></Table.Header>
        <Table.Body>{page.data.items.map(row => <Table.Row id={(row.stream??stream)+row.id} key={(row.stream??stream)+row.id} onAction={()=>{setDetails(null);setError('');setSelected(row);}}><Table.Cell>{row.operation}
          {row.stream&&<small>{row.stream==='files'?t.adminFileActivity:t.adminGovernance}</small>}</Table.Cell>
          <Table.Cell>{row.actorType}<small>{row.actorId}</small></Table.Cell><Table.Cell className="fms-administration-identifier">{row.workspaceId}</Table.Cell>
          <Table.Cell data-date><DateText value={row.occurredAt} locale={locale}/></Table.Cell></Table.Row>)}</Table.Body>
      </AdministrationTable>
      {page.error&&<p className="fms-administration-note" role="status">{page.error}</p>}
    <CursorFooter t={t} busy={page.pending} previous={page.data.previousCursor??null} next={page.data.nextCursor} onPage={page.setCursor} refresh={page.refresh} pageNumber={page.pageNumber}/>
    </>}
    {selected&&<AdministrationDetails portal={portal} title={selected.operation} close={()=>{setSelected(null);setDetails(null);setError('');}}>
      <dl className="fms-administration-services">
        <div><dt>{t.actor}</dt><dd>{selected.actorType} · {selected.actorId}</dd></div>
        <div><dt>{t.adminWorkspaceId}</dt><dd>{selected.workspaceId}</dd></div>
        <div><dt>{t.date}</dt><dd><DateText value={selected.occurredAt} locale={locale}/></dd></div>
        {details&&<div><dt>{details.subjectType}</dt><dd>{details.subjectId}</dd></div>}
        {details&&Object.entries(details.changes).map(([field,value])=><div key={field}><dt>{field}</dt><dd>{String(value??'—')}</dd></div>)}
      </dl>
      {error&&<Alert status="danger"><Alert.Indicator/><Alert.Content><Alert.Description>{error}</Alert.Description></Alert.Content></Alert>}
    </AdministrationDetails>}
  </>;
}
