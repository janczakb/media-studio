import {applyPrimaryColor} from './primary-color';
import {enableStudioInteractions} from './interaction-support';
import {createRoot} from 'react-dom/client';
import {Button,Input,InputGroup,Label,TextField,isRTL} from '@heroui/react';
import {useEffect,useState,type FormEvent} from 'react';
import {Icon,type Messages} from './ui';
import {canonicalLocale,loadStudioLocale,StudioLocalizationProvider,type LoadedStudioLocale,type StudioLocalization} from './workspace-i18n';
import {ViewIcon,ViewOffIcon} from '@hugeicons/core-free-icons';
export interface StudioAuthOptions{screen:string;token?:string;email?:string;prefix:string;home:string;registration:boolean;primaryColor:string;stylesheetUrl:string;locale?:string;localization?:StudioLocalization;}
function AuthForm({options:o,t}:{options:StudioAuthOptions;t:Messages}){
 const [busy,setBusy]=useState(false),[error,setError]=useState(''),[status,setStatus]=useState(''),[visible,setVisible]=useState(false),[qr,setQr]=useState(''),[codes,setCodes]=useState<string[]>([]),[recovery,setRecovery]=useState(false);
 const titles:Record<string,string>={login:t.authLogin,register:t.authRegister,forgot:t.authForgot,reset:t.authReset,verify:t.authVerify,confirm:t.authConfirm,'two-factor':t.authTwoFactor,security:t.authSecurity};
 async function request(path:string,body:Record<string,unknown>={},method='POST'){
  const response=await fetch(o.prefix+path,{method,credentials:'same-origin',headers:{Accept:'application/json','Content-Type':'application/json','X-CSRF-TOKEN':document.querySelector<HTMLMetaElement>('meta[name=csrf-token]')?.content??''},...(method==='GET'?{}:{body:JSON.stringify(body)})});
  const result=await response.json().catch(()=>({}));if(!response.ok)throw new Error(Object.values(result.errors??{}).flat().join(' ')||result.message||t.authRequestFailed);return result;
 }
 async function submit(e:FormEvent<HTMLFormElement>){e.preventDefault();if(busy)return;setBusy(true);setError('');const data=Object.fromEntries(new FormData(e.currentTarget));try{
  if(o.screen==='security'){
   if(!qr){await request('/user/two-factor-authentication');const value=await request('/user/two-factor-qr-code',{},'GET');setQr(value.svg);}
   else{await request('/user/confirmed-two-factor-authentication',{code:data.code});setCodes(await request('/user/two-factor-recovery-codes',{},'GET'));setStatus(t.authTwoFactorEnabled);}
  }else if(o.screen==='verify'){await request('/email/verification-notification');setStatus(t.authVerificationSent);}
  else if(o.screen==='forgot'){try{await request('/forgot-password',data);}catch{}setStatus(t.authResetSent);}
  else if(o.screen==='reset'){await request('/reset-password',{...data,token:o.token,email:o.email});location.href=o.prefix+'/login';}
  else if(o.screen==='confirm'){await request('/user/confirm-password',data);location.href=o.prefix+'/security';}
  else{const result=await request(o.screen==='two-factor'?'/two-factor-challenge':o.screen==='register'?'/register':'/login',data);location.href=result.two_factor?o.prefix+'/two-factor-challenge':o.home;}
 }catch(e){setError(e instanceof Error?e.message:String(e));}finally{setBusy(false);}}
 const field=(name:string,label:string,type='text')=><TextField name={name} isRequired><Label>{label}</Label>{type==='password'?<InputGroup fullWidth variant="secondary"><InputGroup.Input type={visible?'text':'password'} autoComplete={o.screen==='login'||o.screen==='confirm'?'current-password':'new-password'} minLength={o.screen==='register'||o.screen==='reset'?12:undefined} maxLength={128}/><InputGroup.Suffix><Button type="button" isIconOnly size="sm" variant="ghost" aria-label={visible?t.authHidePassword:t.authShowPassword} onPress={()=>setVisible(!visible)}><Icon icon={visible?ViewOffIcon:ViewIcon} size={18}/></Button></InputGroup.Suffix></InputGroup>:<Input variant="secondary" type={type} autoComplete={name==='email'?'email':'name'}/>}</TextField>;
 return <main className="fms-auth-page"><form onSubmit={e=>void submit(e)}><h1>{titles[o.screen]??'Media Studio'}</h1>
 {o.screen==='register'&&field('name',t.name)}
 {['login','register','forgot'].includes(o.screen)&&field('email',t.authEmail,'email')}
 {['login','register','reset','confirm'].includes(o.screen)&&field('password',t.authPassword,'password')}
 {['register','reset'].includes(o.screen)&&field('password_confirmation',t.authPasswordConfirmation,'password')}
 {o.screen==='two-factor'&&<>{field(recovery?'recovery_code':'code',recovery?t.authRecoveryCode:t.authCode)}<Button type="button" variant="ghost" onPress={()=>setRecovery(!recovery)}>{recovery?t.authUseCode:t.authUseRecoveryCode}</Button></>}
 {o.screen==='verify'&&<p>{t.authVerifyHint}</p>}
 {o.screen==='security'&&<><p>{t.authSecurityHint}</p>{qr&&<><div className="fms-auth-qr" dangerouslySetInnerHTML={{__html:qr}}/>{field('code',t.authCode)}</>}{codes.length>0&&<ul>{codes.map(code=><li key={code}><code>{code}</code></li>)}</ul>}</>}
 {error&&<p role="alert">{error}</p>}{status&&<p role="status">{status}</p>}
 <Button type="submit" isDisabled={busy} className="fms-auth-submit">{busy?t.authPending:o.screen==='verify'?t.authResend:o.screen==='security'?(qr?t.authConfirmCode:t.authSetupTwoFactor):t.authContinue}</Button>
 <nav>{o.screen==='login'?<><a href={o.prefix+'/forgot-password'}>{t.authForgotLink}</a>{o.registration&&<a href={o.prefix+'/register'}>{t.authCreateAccount}</a>}</>:<a href={o.screen==='security'?o.home:o.prefix+'/login'}>{o.screen==='security'?t.authBackToStudio:t.authBackToLogin}</a>}</nav>
 </form></main>;
}
function LocalizedAuth({options}:{options:StudioAuthOptions}) {
  const locale=canonicalLocale(options.locale) ?? canonicalLocale(document.documentElement.lang) ?? 'en';
  const [catalog,setCatalog]=useState<LoadedStudioLocale>();
  const [failedLocale,setFailedLocale]=useState<string>();
  useEffect(()=>{
    let active=true;
    void loadStudioLocale(locale,options.localization).then(value=>{if(active)setCatalog(value);},()=>{if(active)setFailedLocale(locale);});
    return ()=>{active=false;};
  },[locale,options.localization]);
  if(failedLocale===locale)return <main className="fms-auth-page"><button type="button" onClick={()=>location.reload()} aria-label={options.localization?.bootstrap?.retry ?? '↻'}>↻</button></main>;
  if(catalog?.locale!==locale)return null;
  const direction=isRTL(locale)?'rtl':'ltr';
  return <StudioLocalizationProvider value={{...catalog,pending:false,requestLocale:()=>{}}}>
    <div lang={locale} dir={direction}><AuthForm options={options} t={catalog.messages}/></div>
  </StudioLocalizationProvider>;
}
export function mountStudioAuth(host:HTMLElement,options:StudioAuthOptions){enableStudioInteractions();const shadow=host.attachShadow({mode:'open'}),link=document.createElement('link');link.rel='stylesheet';link.href=options.stylesheetUrl;const el=document.createElement('div');el.className='fms-root light';applyPrimaryColor(el,options.primaryColor);shadow.append(link,el);const root=createRoot(el);root.render(<LocalizedAuth options={options}/>);return {destroy(){root.unmount();link.remove();el.remove();}};}
