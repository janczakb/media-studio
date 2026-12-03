import {Tabs} from '@heroui/react';
import {createRoot} from 'react-dom/client';
import {FileComments} from './components/library/FileComments';
import {browserTimeZone, TimePreferences} from './components/layout/TimePreferences';
import {loadStudioLocale, resolveStudioLocale} from './workspace-i18n';
import type {CommentPage, CommentTransport, FileComment} from './contracts';

interface GuestCommentOptions {
  endpoint: string;
  csrfToken: string;
  locale: string;
  author: string;
  error: string;
  stylesheetUrl: string;
  signal: AbortSignal;
}

type GuestComment = Pick<FileComment, 'id' | 'body' | 'createdAt'>;

export async function mountGuestFileComments(host: HTMLElement, options: GuestCommentOptions) {
  options.signal.throwIfAborted();
  const shadow=host.attachShadow({mode:'open'});
  const css=document.createElement('link');
  css.rel='stylesheet';
  css.href=options.stylesheetUrl;
  const styled=new Promise<void>((resolve,reject)=>{
    css.onload=()=>resolve();
    css.onerror=()=>reject(new Error(options.error));
  });
  shadow.append(css);
  const [{messages,locale}]=await Promise.all([loadStudioLocale(resolveStudioLocale(options.locale)),styled]);
  options.signal.throwIfAborted();

  const container=document.createElement('div');
  const theme=matchMedia('(prefers-color-scheme: dark)');
  const setTheme=()=>{container.className=`fms-root fms-guest-comment-surface ${theme.matches?'dark':'light'}`;};
  setTheme();
  theme.addEventListener('change',setTheme);
  shadow.append(container);

  async function request<T>(url: URL, signal: AbortSignal, body?: string): Promise<T> {
    const headers=new Headers({Accept:'application/json'});
    if(body!==undefined){
      headers.set('Content-Type','application/json');
      headers.set('X-CSRF-TOKEN',options.csrfToken);
    }
    const response=await fetch(url,{headers,signal,...(body===undefined?{}:{method:'POST',body:JSON.stringify({body})})});
    if(!response.ok){
      if(response.status===403||response.status===404)throw Object.assign(new Error(options.error),{status:response.status});
      const details=await response.json().catch(()=>null);
      throw new Error(details?.message??options.error);
    }
    return response.json();
  }

  const card=(value:GuestComment):FileComment=>({
    ...value,updatedAt:value.createdAt,author:{name:options.author,avatarUrl:null},
    mentions:[],revision:1,resolved:false,canEdit:false,canResolve:false,
  });
  const transport:Pick<CommentTransport,'list'|'create'>={
    async list(_workspace,_entry,_filter,cursor,signal){
      const url=new URL(options.endpoint);
      if(cursor)url.searchParams.set('cursor',cursor);
      const page=await request<Omit<CommentPage,'items'>&{items:GuestComment[]}>(url,signal);
      return {...page,items:page.items.map(card)};
    },
    async create(_workspace,_entry,input,signal){
      return card(await request<GuestComment>(new URL(options.endpoint),signal,input.body));
    },
  };
  const app=createRoot(container);
  options.signal.addEventListener('abort',()=>{
    theme.removeEventListener('change',setTheme);
    app.unmount();
  },{once:true});
  app.render(<TimePreferences zone={browserTimeZone()} locale={locale} hourCycle={null}>
    <div className="fms-preview-layout fms-guest-comment-layout">
      <section className="fms-inspector is-comments">
        <header className="fms-inspector-header">
          <Tabs variant="secondary" selectedKey="comments"><Tabs.ListContainer>
            <Tabs.List aria-label={messages.comments}><Tabs.Tab id="comments">{messages.comments}<Tabs.Indicator/></Tabs.Tab></Tabs.List>
          </Tabs.ListContainer></Tabs>
        </header>
        <FileComments workspace="share" entry={options.endpoint} t={messages} transport={transport} portal={container} controls={null}/>
      </section>
    </div>
  </TimePreferences>);
}
