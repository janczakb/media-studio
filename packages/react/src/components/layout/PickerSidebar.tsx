import {Label, ListBox, Select} from '@heroui/react';
import type {Workspace} from '../../contracts';
import type {FolderSummary, FolderTreeClient} from '../../folders/FolderTreeClient';
import type {Messages} from '../../ui';
import {SidebarFolderTree} from './SidebarFolderTree';

export function PickerWorkspaceSelect({workspaces,active,onChange,portal,t}:{workspaces:Workspace[];active:string;onChange:(id:string)=>void;portal:HTMLDivElement;t:Messages}) {
  if(workspaces.length<2)return null;
  return <div className="fms-picker-workspaces"><Select variant="secondary" aria-label={t.workspaces} value={active} onChange={key=>{if(typeof key==='string'&&workspaces.some(workspace=>workspace.id===key))onChange(key);}}>
    <Select.Trigger><Select.Value/><Select.Indicator/></Select.Trigger>
    <Select.Popover UNSTABLE_portalContainer={portal}><ListBox>{workspaces.map(workspace=><ListBox.Item key={workspace.id} id={workspace.id} textValue={workspace.name}><Label>{workspace.name}</Label><ListBox.ItemIndicator/></ListBox.Item>)}</ListBox></Select.Popover>
  </Select></div>;
}

/** Picker navigation shares the bounded tree, without management/trash destinations. */
export function PickerSidebar({client,path,collapsed,selected,preferenceKey,onRoot,onFolder,workspaceSelector,t}:{client:FolderTreeClient|null;path:readonly FolderSummary[];collapsed:boolean;selected:string|null;preferenceKey:string;onRoot:()=>void;onFolder:(folder:FolderSummary)=>void;workspaceSelector?:React.ReactNode;t:Messages}) {
  return <>
    {workspaceSelector&&<div className="fms-picker-sidebar-workspaces">{workspaceSelector}</div>}
    <div className="fms-sidebar-heading">{t.library}</div>
    <nav className="fms-context-nav" aria-label={t.library}>
      <div className="fms-sidebar-content">{client&&<SidebarFolderTree key={client.workspace} client={client} path={path} collapsed={collapsed} active selected={selected} preferenceKey={preferenceKey} t={t} onRoot={onRoot} onFolder={onFolder} canMove={false}/>}</div>
    </nav>
  </>;
}
