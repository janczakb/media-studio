import {Button, Dropdown, Label} from '@heroui/react';
import {Download01Icon, MoreHorizontalIcon, ViewIcon} from '@hugeicons/core-free-icons';
import {useLayoutEffect} from 'react';
import {createRoot} from 'react-dom/client';
import {Icon} from './ui';

interface PreviewMenuOptions {
  stylesheetUrl: string;
  label: string;
  openLabel: string;
  downloadLabel: string;
  preview: HTMLAnchorElement;
  download: HTMLAnchorElement;
  fallback: HTMLElement;
  signal: AbortSignal;
}

function PreviewMenu({options, portal}: {options: PreviewMenuOptions; portal: HTMLDivElement}) {
  useLayoutEffect(()=>{
    options.fallback.hidden=true;
    return ()=>{ options.fallback.hidden=false; };
  },[options.fallback]);
  return <Dropdown>
    <Button className="fms-guest-preview-trigger" isIconOnly variant="ghost" size="sm" aria-label={options.label}>
      <Icon icon={MoreHorizontalIcon} size={20} strokeWidth={1.5}/>
    </Button>
    <Dropdown.Popover className="fms-guest-preview-menu" isNonModal placement="bottom end" UNSTABLE_portalContainer={portal}>
      <Dropdown.Menu aria-label={options.label} onAction={id=>{
        if(id==='preview') options.preview.click();
        if(id==='download') options.download.click();
      }}>
        <Dropdown.Item id="preview" textValue={options.openLabel}><Icon icon={ViewIcon} size={20}/><Label>{options.openLabel}</Label></Dropdown.Item>
        {!options.download.hidden&&<Dropdown.Item id="download" textValue={options.downloadLabel}><Icon icon={Download01Icon} size={20}/><Label>{options.downloadLabel}</Label></Dropdown.Item>}
      </Dropdown.Menu>
    </Dropdown.Popover>
  </Dropdown>;
}

export async function mountGuestPreviewMenu(host: HTMLDivElement, options: PreviewMenuOptions) {
  options.signal.throwIfAborted();
  const shadow=host.attachShadow({mode:'open'});
  const sheet=document.createElement('link');
  sheet.rel='stylesheet';
  sheet.href=options.stylesheetUrl;
  const styled=new Promise<void>((resolve,reject)=>{
    sheet.onload=()=>resolve();
    sheet.onerror=()=>reject(new Error('Preview menu styles unavailable.'));
  });
  shadow.append(sheet);
  await styled;
  options.signal.throwIfAborted();
  const container=document.createElement('div');
  const theme=matchMedia('(prefers-color-scheme: dark)');
  const setTheme=()=>{ container.className=`fms-root fms-guest-preview-menu-surface ${theme.matches?'dark':'light'}`; };
  setTheme();
  theme.addEventListener('change',setTheme);
  shadow.append(container);

  const root=createRoot(container);
  options.signal.addEventListener('abort',()=>{
    theme.removeEventListener('change',setTheme);
    root.unmount();
  },{once:true});
  root.render(<PreviewMenu options={options} portal={container}/>);
}
