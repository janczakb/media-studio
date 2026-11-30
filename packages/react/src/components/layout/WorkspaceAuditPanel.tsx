import {Button,Spinner} from '@heroui/react';
import {useWorkspaceMessages} from '../../workspace-i18n';
import type {ManagementTransport} from '../../management-contracts';
import {CursorFooter,DateText,useCursorPage,useManagementMessages} from '../management/shared';

export function WorkspaceAuditPanel({workspace,transport}:{workspace:string;transport:ManagementTransport}) {
  const t=useManagementMessages();
  const {locale}=useWorkspaceMessages();
  const {data,error,pending,refresh,setCursor,pageNumber}=useCursorPage(
    transport.governanceAudit?(cursor,signal)=>transport.governanceAudit!(workspace,cursor,signal):undefined, workspace,
  );
  const labels:Record<string,string>={
    'member.added':t.auditMemberAdded,'member.role_changed':t.auditMemberChanged,
    'member.removed':t.auditMemberRemoved,'review.decided':t.auditReviewDecided,
    'review.published':t.auditReviewPublished,'asset.rights_changed':t.auditRightsChanged,
    'invitation.issued':t.auditInvitationIssued,'invitation.revoked':t.auditInvitationRevoked,'invitation.accepted':t.auditInvitationAccepted,
    'portal.updated':t.auditPortalUpdated,'template.applied':t.folderTemplateApplied,'group.saved':t.auditGroupSaved,'group.deleted':t.auditGroupDeleted,
  };
  function downloadPage() {
    if(!data?.items.length)return;
    const file=new Blob([JSON.stringify(data.items,null,2)+'\n'],{type:'application/json'});
    const url=URL.createObjectURL(file);
    const link=document.createElement('a');
    link.href=url;
    link.download='studio-audit-page-'+pageNumber+'.json';
    link.click();
    setTimeout(()=>URL.revokeObjectURL(url),1000);
  }
  return <section aria-label={t.governanceAudit} className="fms-workspace-general">
    {pending&&<Spinner size="sm" aria-label={t.loading}/>}
    {error&&<p role="alert" className="fms-error">{error} <Button size="sm" variant="tertiary" onPress={refresh}>{t.retry}</Button></p>}
    {data&&data.items.length===0&&<p>{t.governanceAuditEmpty}</p>}
    {data&&data.items.length>0&&<Button size="sm" variant="secondary" isDisabled={pending} onPress={downloadPage}>{t.auditExportPage}</Button>}
    {data&&data.items.length>0&&<ul className="fms-audit-events">
      {data.items.map(event=><li key={event.id}>
        <strong>{labels[event.operation]??event.operation}</strong><DateText value={event.occurredAt} locale={locale}/>
        <small>{event.actor.type} / {event.actor.id}</small><small>{event.subject.type} / {event.subject.id}</small>
      </li>)}
    </ul>}
    <CursorFooter previous={data?.previousCursor??null} next={data?.nextCursor??null} pageNumber={pageNumber}
      busy={pending} onPage={setCursor} refresh={refresh} t={t}/>
  </section>;
}
