import {useLayoutEffect,useState} from 'react';
import {createRoot} from 'react-dom/client';
import {flushSync} from 'react-dom';
import {SidebarFolderTree} from './components/layout/SidebarFolderTree';
import {FolderTreeClient, type FolderSummary} from './folders/FolderTreeClient';
import {enableStudioInteractions} from './interaction-support';
import {loadStudioLocale, resolveStudioLocale} from './workspace-i18n';
import type {Messages} from './ui';

interface GuestFolderOptions {
  collectionUrl: string;
  foldersUrl: string;
  stylesheetUrl: string;
  locale: string;
  scope: string;
  selected: string | null;
  path: FolderSummary[];
  collectionLabel: string;
}

function FolderOutline({client, options, t, onReady}: {client: FolderTreeClient; options: GuestFolderOptions; t: Messages; onReady: () => void}) {
  const [location,setLocation]=useState(()=>({selected:options.selected,path:options.path}));
  useLayoutEffect(()=>{
    const select=(event:Event)=>flushSync(()=>setLocation((event as CustomEvent<typeof location>).detail));
    document.addEventListener('fms-portal-folder-changed',select);
    return ()=>document.removeEventListener('fms-portal-folder-changed',select);
  },[]);

  const navigate=(url:URL)=>{
    const event=new CustomEvent('fms-portal-follow-folder',{detail:url,cancelable:true});
    if(document.dispatchEvent(event))window.location.assign(url);
  };
  return <div className="fms-sidebar fms-portal-sidebar" role="navigation" aria-label={options.collectionLabel}>
    <div className="fms-context-nav">
      <SidebarFolderTree client={client} path={location.path} active collapsed={location.path.length>8} selected={location.selected}
        defaultRootExpanded onInitialReady={onReady} canMove={false} preferenceKey="fms.client-portal" t={{...t,files:options.collectionLabel}}
        onRoot={()=>navigate(new URL(options.collectionUrl))} onFolder={folder=>{
          const url=new URL(options.collectionUrl);
          url.searchParams.set('parent',folder.id);
          navigate(url);
        }}/>
    </div>
  </div>;
}

export async function mountGuestFolderTree(host: HTMLElement, options: GuestFolderOptions): Promise<void> {
  const shadow=host.attachShadow({mode:'open'});
  const css=document.createElement('link');
  css.rel='stylesheet';
  css.href=options.stylesheetUrl;
  const sheet=new Promise<void>((resolve,reject)=>{
    css.onload=()=>resolve();
    css.onerror=()=>reject(new Error('Folder styles unavailable.'));
  });
  shadow.append(css);
  const [{messages}]=await Promise.all([loadStudioLocale(resolveStudioLocale(options.locale)),sheet]);
  enableStudioInteractions();
  const theme=matchMedia('(prefers-color-scheme: dark)');
  const root=document.createElement('div');
  const setTheme=()=>{root.className=`fms-root fms-guest-folder-surface ${theme.matches?'dark':'light'}`;};
  setTheme();
  theme.addEventListener('change',setTheme);
  shadow.append(root);
  const client=new FolderTreeClient(options.scope,async (_workspace,query,cursor,signal)=>{
    const url=new URL(options.foldersUrl);
    url.searchParams.set('limit',String(query.limit??40));
    if(query.parent)url.searchParams.set('parent',query.parent);
    if(cursor)url.searchParams.set('cursor',cursor);
    const response=await fetch(url,{signal,headers:{Accept:'application/json'}});
    if(!response.ok)throw new Error(messages.retry);
    return response.json();
  },{pageSize:40});
  const refresh=()=>client.refresh();
  document.addEventListener('fms-portal-entries-changed',refresh);
  const app=createRoot(root);
  window.addEventListener('pagehide',event=>{
    if(event.persisted)return;
    theme.removeEventListener('change',setTheme);
    document.removeEventListener('fms-portal-entries-changed',refresh);
    app.unmount();
    client.destroy();
  });
  const activePage=document.querySelector<HTMLElement>('.portal-main');
  const selected=activePage?.dataset.currentParent || null;
  const path:FolderSummary[]=activePage?.dataset.folderPath?JSON.parse(activePage.dataset.folderPath):options.path;
  const showTree=()=>host.parentElement?.setAttribute('data-tree-ready','');
  app.render(<FolderOutline client={client} options={{...options,selected,path}} t={messages} onReady={showTree}/>);
}
