import {Button, SearchField} from '@heroui/react';
import {ArrowRight01Icon, Search01Icon, Tag01Icon} from '@hugeicons/core-free-icons';
import {HugeiconsIcon} from '@hugeicons/react';
import {useEffect, useState} from 'react';
import type {CursorPage, ManagementTransport, StudioTag} from '../../management-contracts';
import {Icon} from '../../ui';
import {CursorFooter, ListState, PageFrame, VirtualRows, useManagementMessages, useCursorPage} from './shared';

export function TagsPage({workspace,transport,onOpenTag}:{workspace:string;transport:ManagementTransport;onOpenTag:(tag:StudioTag)=>void}) {
  const t=useManagementMessages();
  const [search,setSearch]=useState('');
  const [settled,setSettled]=useState('');
  useEffect(()=>{
    const timer=setTimeout(()=>setSettled(search.trim()),250);
    return ()=>clearTimeout(timer);
  },[search]);
  const identity=JSON.stringify([workspace,settled]);
  const page=useCursorPage<StudioTag,CursorPage<StudioTag>>(transport.tags?(cursor,signal)=>transport.tags!(workspace,settled,cursor,signal):undefined,identity);
  const tags=Array.from(new Map(page.data?.items.map(tag=>[tag.id,tag])).values());
  const pending=page.pending||search.trim()!==settled;
  return <PageFrame className="fms-tags-page" title={t.tags} hint={t.tagsHint}>
    <div className="fms-management-filters">
      <SearchField className="fms-management-search" variant="secondary" aria-label={t.searchTags} value={search} onChange={setSearch}>
        <SearchField.Group>
          <SearchField.SearchIcon><HugeiconsIcon icon={Search01Icon} size={16} strokeWidth={2}/></SearchField.SearchIcon>
          <SearchField.Input placeholder={t.searchTags} maxLength={100}/>
          <SearchField.ClearButton aria-label={t.clearSearch}/>
        </SearchField.Group>
      </SearchField>
    </div>
    {pending||!tags.length
      ? <ListState kind="tags" pending={pending} error={page.error} empty={t.tagEmpty} available={page.available} retry={page.refresh} t={t}/>
      : <VirtualRows rowHeight={44} items={tags} identity={identity+page.cursor} getKey={tag=>tag.id} render={tag=>(
        <Button variant="ghost" className="fms-tag-row-action" aria-label={`${t.openTag}: ${tag.label}`} onPress={()=>onOpenTag(tag)}>
          <span className="fms-tag-row-icon" aria-hidden="true"><Icon icon={Tag01Icon} size={16}/></span>
          <span className="fms-tag-row-name" title={tag.label}>{tag.label}</span>
          {(tag.locale||tag.type)&&<span className="fms-tag-row-meta">{[tag.locale,tag.type].filter(Boolean).join(' · ')}</span>}
          <span className="fms-tag-row-arrow" aria-hidden="true"><Icon icon={ArrowRight01Icon} size={16}/></span>
        </Button>
      )}/>}
    <CursorFooter pageNumber={page.pageNumber} previous={page.data?.previousCursor??null} next={page.data?.nextCursor??null} busy={pending} onPage={page.setCursor} refresh={page.refresh} t={t}/>
  </PageFrame>;
}
