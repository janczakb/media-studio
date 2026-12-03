import {createRoot} from 'react-dom/client';
import {useLayoutEffect, useRef, useState} from 'react';
import {UploadMenu} from './components/library/LibraryMenus';
import {TransferPanel} from './components/library/TransferPanel';
import {enableStudioInteractions} from './interaction-support';
import {createTransferQueue, createUploadTransport, type TransferQueue} from './uploads';
import {loadStudioLocale, resolveStudioLocale} from './workspace-i18n';
import type {Messages} from './ui';

interface GuestUploadOptions {
  baseUrl: string;
  csrfToken: string;
  accept: string;
  allowFolders: boolean;
  currentParent: () => string | null;
  locale: string;
  stylesheetUrl: string;
  trigger: HTMLElement;
  onComplete: () => void;
}

function GuestControls({queue, t, portal, options}: {queue: TransferQueue; t: Messages; portal: HTMLDivElement; options: GuestUploadOptions}) {
  const files = useRef<HTMLInputElement>(null);
  const folders = useRef<HTMLInputElement>(null);
  const allowFolders = options.allowFolders && 'webkitdirectory' in HTMLInputElement.prototype;
  const [error, setError] = useState(false);
  const [open, setOpen] = useState(false);
  const [focus, setFocus] = useState<'first'|'last'>('first');
  const trigger = useRef(options.trigger);

  useLayoutEffect(() => {
    const element = trigger.current;
    const details = element.closest('details')!;
    const activate = (event: MouseEvent) => {
      if (details.open) return;
      event.preventDefault();
      setFocus('first');
      setOpen(value => !value);
    };
    const keyboard = (event: KeyboardEvent) => {
      if (details.open || (event.key!=='ArrowDown' && event.key!=='ArrowUp')) return;
      event.preventDefault();
      setFocus(event.key==='ArrowUp'?'last':'first');
      setOpen(true);
    };
    element.setAttribute('aria-haspopup', 'menu');
    element.addEventListener('click', activate);
    element.addEventListener('keydown', keyboard);
    return () => {
      element.removeAttribute('aria-haspopup');
      element.removeAttribute('aria-expanded');
      element.removeEventListener('click', activate);
      element.removeEventListener('keydown', keyboard);
    };
  }, []);
  useLayoutEffect(() => {
    const element = trigger.current;
    const details = element.closest('details')!;
    const syncExpanded = () => element.setAttribute('aria-expanded', String(open || details.open));
    syncExpanded();
    details.addEventListener('toggle', syncExpanded);
    return () => details.removeEventListener('toggle', syncExpanded);
  }, [open]);

  const add = (input: HTMLInputElement) => {
    setError(false);
    try {
      if (input.files?.length) queue.enqueue(input.files, {workspaceId: 'share', parentId: options.currentParent()});
    } catch {
      setError(true);
    } finally {
      input.value = '';
    }
  };

  return <>
    <input ref={files} type="file" multiple hidden accept={options.accept} onChange={event=>add(event.currentTarget)}/>
    {allowFolders&&<input ref={input=>{folders.current=input;input?.setAttribute('webkitdirectory','');}} type="file" multiple hidden onChange={event=>add(event.currentTarget)}/>}
    <UploadMenu upload={()=>files.current?.click()} folder={allowFolders?()=>folders.current?.click():undefined} portal={portal} t={t} trigger={{ref:trigger,open,setOpen,focus}}/>
    {error&&<span className="fms-guest-upload-error" role="alert">{t.failed}</span>}
    <TransferPanel queue={queue} t={t}/>
  </>;
}

export async function mountGuestUploads(host: HTMLElement, options: GuestUploadOptions): Promise<void> {
  const shadow = host.attachShadow({mode: 'open'});
  const style = document.createElement('link');
  style.rel = 'stylesheet';
  style.href = options.stylesheetUrl;
  const ready = new Promise<void>((resolve,reject) => {
    style.onload = () => resolve();
    style.onerror = () => reject(new Error('Upload styles unavailable.'));
  });
  shadow.append(style);
  const [{messages}] = await Promise.all([loadStudioLocale(resolveStudioLocale(options.locale)), ready]);
  enableStudioInteractions();
  const root = document.createElement('div');
  const theme = matchMedia('(prefers-color-scheme: dark)');
  const setTheme = () => {root.className = `fms-root fms-guest-upload ${theme.matches?'dark':'light'}`;};
  setTheme();
  theme.addEventListener('change', setTheme);
  shadow.append(root);

  const transport = createUploadTransport({baseUrl: options.baseUrl, scope: 'share', csrfToken: () => options.csrfToken});
  const queue = createTransferQueue({transport, onComplete: options.onComplete});
  const app = createRoot(root);
  window.addEventListener('pagehide', event => {
    if (event.persisted) return;
    theme.removeEventListener('change', setTheme);
    queue.destroy();
    app.unmount();
  });
  app.render(<GuestControls queue={queue} t={messages} portal={root} options={options}/>);
}

export {mountGuestFolderTree} from "./GuestFolderTree";

export {mountGuestFileComments} from "./GuestFileComments";

export {mountGuestPreviewMenu} from "./GuestPreviewMenu";
