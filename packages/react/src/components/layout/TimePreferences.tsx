import {defaultLocale} from '../../workspace-i18n';
import {createContext,useContext,useMemo,type ReactNode} from 'react';
export const browserTimeZone=()=>Intl.DateTimeFormat().resolvedOptions().timeZone||'UTC';
export function validTimeZone(value:unknown):value is string {if(typeof value!=='string')return false;try{new Intl.DateTimeFormat('en',{timeZone:value}).format();return true;}catch{return false;}}
const TimeContext=createContext<{zone?:string;locale?:string;hourCycle?:12|24|null}>({});
export function TimePreferences({zone,locale,hourCycle,children}:{zone:string;locale:string;hourCycle:12|24|null;children:ReactNode}){const value=useMemo(()=>({zone,locale,hourCycle}),[zone,locale,hourCycle]);return <TimeContext value={value}>{children}</TimeContext>;}
export const useStudioTimeZone=()=>useContext(TimeContext).zone??browserTimeZone();
export const useStudioLocale=()=>useContext(TimeContext).locale??defaultLocale;
export const useStudioHourCycle=()=>useContext(TimeContext).hourCycle;
export function useDateText(locale?:string){
  const fallback=useStudioLocale(),language=locale??fallback,timeZone=useStudioTimeZone(),clock=useStudioHourCycle();
  return useMemo(()=>{
    const formatter=new Intl.DateTimeFormat(language,{dateStyle:'medium',timeStyle:'short',timeZone,
      ...(clock?{hourCycle:clock===12?'h12':'h23'}:{})});
    return (value:string|null)=>value&&Number.isFinite(Date.parse(value))?formatter.format(new Date(value)):'—';
  },[language,timeZone,clock]);
}
