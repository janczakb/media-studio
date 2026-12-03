import {useEffect, useState} from 'react';

const keys = ['tab','workspace','state','kind','failure','search','tenant','owner','stream','actor','operation','after','before','accessStatus','used','expiring','days','actorType','scope'] as const;
type Location = Partial<Record<typeof keys[number], string | undefined>>;

function read(): Location {
  const params = new URLSearchParams(window.location.search);
  if (params.get('fmsView') !== 'administration') return {};
  return Object.fromEntries(keys.flatMap(key => {
    const value = params.get('fmsAdmin_' + key);
    return value ? [[key, value]] : [];
  }));
}

export function useAdministrationLocation() {
  const [location,setLocation] = useState<Location>(read);
  useEffect(()=>{
    const update = () => setLocation(read());
    window.addEventListener('popstate',update);
    return () => window.removeEventListener('popstate',update);
  },[]);
  return [location,(changes:Location,reset=false)=>{
    const next = {...(reset?{}:location),...changes};
    setLocation(next);
    const url = new URL(window.location.href);
    if (url.searchParams.get('fmsView') !== 'administration') return;
    for (const key of keys) {
      const value = next[key];
      if (value) url.searchParams.set('fmsAdmin_'+key,value);
      else url.searchParams.delete('fmsAdmin_'+key);
    }
    if (url.href !== window.location.href) window.history.replaceState(window.history.state,'',url);
  }] as const;
}

export type AdministrationLocation = ReturnType<typeof useAdministrationLocation>;
