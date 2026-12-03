import {ext} from '../core/webextension';
import {admitJobs,jobFor,list,readBlob,remove,storedBytesLimit,updateJob,database} from '../core/storage';
import {httpUrl} from '../core/urls';
import type {Asset,Job,CaptureTagInput,StoredBlob,UploadPolicy,UploadSession} from '../core/types';
import {api,ApiError,workspacePath} from './api';
import {connection,preferences} from './settings';
import {downloadWithFallback,fileName} from './download';
const active=new Map<string,AbortController>();let draining=false;let drainAgain=false;
export async function enqueue(assets:Asset[],connectionId:string,parent:string|null,tags:string[]=[],description='',tagRefs:CaptureTagInput[]=[]):Promise<string[]>{
 await connection(connectionId);if(assets.length<1||assets.length>300||tags.length>32||tagRefs.length>32||description.length>4000)throw new Error('Select between 1 and 300 files.');
 const jobs=assets.map(asset=>({...jobFor({...asset,name:asset.name.slice(0,160),description:asset.description.slice(0,4000)},connectionId,parent,[...new Set([...(asset.tags??[]),...tags])].slice(0,32),description),tagRefs}));await admitJobs(jobs);await ext.alarms.create('flex-capture-queue',{periodInMinutes:0.5});void drain().catch(reportQueueError);return jobs.map(j=>j.id);
}
async function persistBlob(id:string,blob:Blob,attemptId:string):Promise<void> {
 const db=await database();
 await new Promise<void>((resolve,reject)=>{
  const tx=db.transaction(['blobs','jobs'],'readwrite');
  const store=tx.objectStore('blobs');
  let failure:Error|null=null;
  const write=()=>{
   const request=store.getAll();
   request.onsuccess=()=>{
    const bytes=(request.result as StoredBlob[]).filter(value=>value.id!==id).reduce((total,value)=>total+value.blob.size,0);
    if(bytes+blob.size>storedBytesLimit){
     failure=new Error('Local capture storage is full. Finish or remove queued captures.');
     tx.abort();
     return;
    }
    store.put({id,blob});
   };
  };
  const request=tx.objectStore('jobs').get(id);
  request.onsuccess=()=>{
   if((request.result as Job|undefined)?.attemptId===attemptId)write();
   else {failure=new DOMException('Upload attempt superseded.','AbortError');tx.abort();}
  };
  tx.oncomplete=()=>resolve();
  tx.onabort=()=>reject(failure??tx.error);
  tx.onerror=()=>reject(tx.error);
 });
}
export async function action(id:string,operation:'pause'|'resume'|'retry'|'cancel'):Promise<void> {
 const previous=active.get(id);
 const job=await updateJob(id,current=>{
  if(current.state==='done'||current.state==='cancelled')return;
  return {...current,attemptId:null,
   state:operation==='pause'?'paused':operation==='cancel'?'cancelled':'queued',
   error:null,attempts:operation==='retry'?0:current.attempts,nextAttemptAt:0,updatedAt:Date.now()};
 });
 if(!job)return;
 previous?.abort();
 if(operation==='cancel'){
  await remove('blobs',id);
  if(job.session){
   try{
    const c=await connection(job.connectionId);
    await api(c,workspacePath(c,`upload-sessions/${job.session}`),'DELETE');
   }catch{ /* Server TTL also cleans abandoned sessions. */ }
  }
 }
 void drain().catch(reportQueueError);
}
export async function clearFinished():Promise<void>{for(const j of await list<Job>('jobs'))if(['done','cancelled'].includes(j.state)){await remove('jobs',j.id);await remove('blobs',j.id);}}
async function run(candidate:Job):Promise<void>{
 const controller=new AbortController();
 active.set(candidate.id,controller);
 const signal=controller.signal;
 const attemptId=crypto.randomUUID();
 let last=0;
 try{
 const claimed=await updateJob(candidate.id,current=>current.state==='queued'&&current.nextAttemptAt<=Date.now()
  ? {...current,attemptId,state:'downloading',updatedAt:Date.now()} : undefined);
 if(!claimed)return;
 const job=claimed;
 const update=async(patch:Partial<Job>,downloadingOnly=false)=>{
  signal.throwIfAborted();
  const saved=await updateJob(job.id,current=>{
   if(current.attemptId!==attemptId||current.state==='done'||(downloadingOnly&&current.state!=='downloading'))return;
   return {...current,...patch,updatedAt:Date.now()};
  });
  if(!saved&&!downloadingOnly)throw new DOMException('Upload attempt superseded.','AbortError');
  if(saved&&!downloadingOnly)Object.assign(job,saved);
 };
 const c=await connection(job.connectionId);
 if(!job.entry){
 const prefs=await preferences();
 const policy=await api<UploadPolicy>(c,workspacePath(c,'upload-policy'),'GET',undefined,signal);
 let blob=await readBlob(job.id)??(job.asset.localBlobId?await readBlob(job.asset.localBlobId):undefined);
 if(!blob&&job.asset.localBlobId)throw new ApiError(410,'This screenshot has expired. Capture the page again.');
 if(!blob){await update({state:'downloading',loaded:0});blob=await downloadWithFallback(job.asset,Math.min(prefs.maxDownloadBytes,policy.enabled?policy.maxBytes:policy.ordinaryMaxBytes),signal,(loaded,total)=>{if(Date.now()-last>500){last=Date.now();void update({loaded,size:total},true).catch(()=>{});}},prefs.browserSession);await persistBlob(job.id,blob,attemptId);}
 signal.throwIfAborted();await update({state:'uploading',loaded:0,size:blob.size});
 const name=fileName(job.asset,blob);let entry:{id:string};
 if(policy.enabled&&blob.size>Math.min(policy.chunkBytes,policy.ordinaryMaxBytes)){
  let session=job.session?await api<UploadSession>(c,workspacePath(c,`upload-sessions/${job.session}`),'GET',undefined,signal):await api<UploadSession>(c,workspacePath(c,'upload-sessions'),'POST',{name,size:blob.size,mime:blob.type,parent:job.parent,key:job.id,direct:false},signal);
  await update({session:session.id});if(session.entry)entry=session.entry;
  else {if(!Number.isSafeInteger(session.chunkBytes)||session.chunkBytes<65536||session.chunkBytes>32*1024*1024)throw new Error('Invalid upload part size.');
   const parts=Math.ceil(blob.size/session.chunkBytes),accepted=new Set(session.acceptedParts);for(let index=0;index<parts;index++){signal.throwIfAborted();if(!accepted.has(index))await api(c,workspacePath(c,`upload-sessions/${session.id}/parts/${index}`),'PUT',blob.slice(index*session.chunkBytes,(index+1)*session.chunkBytes),signal);await update({loaded:Math.min(blob.size,(index+1)*session.chunkBytes)});}
   entry=await api(c,workspacePath(c,`upload-sessions/${session.id}/complete`),'POST',{},signal);
  }
 }else {if(blob.size>policy.ordinaryMaxBytes)throw new Error('Enable chunk uploads in Studio for this file.');const body=new FormData();body.append('file',blob,name);body.append('key',job.id);if(job.parent)body.append('parent',job.parent);entry=await api(c,workspacePath(c,'uploads'),'POST',body,signal);}
 await update({entry:entry.id,loaded:blob.size});
 }
 const source=httpUrl(job.asset.pageUrl);if(source)await api(c,workspacePath(c,`captures/${job.entry}`),'POST',{key:job.id,sourceUrl:source,description:job.description||job.asset.description,tags:job.tags,tagRefs:job.tagRefs??[]},signal);
 await update({state:'done',attemptId:null,error:null});await remove('blobs',job.id);
 }catch(error){
  const retry=!(error instanceof ApiError)||error.status===429||error.status>=500;
  await updateJob(candidate.id,current=>{
   if(current.attemptId!==attemptId||current.state==='done')return;
   const attempts=current.attempts+1;
   return {...current,attemptId:null,state:retry&&attempts<4?'queued':'error',
    error:error instanceof Error?error.message:'Upload failed.',attempts,updatedAt:Date.now(),nextAttemptAt:Date.now()+Math.min(120000,5000*2**attempts)};
  });
 }finally{
  active.delete(candidate.id);
 }
}
export async function drain():Promise<void>{if(draining){drainAgain=true;return;}draining=true;try{
 const prefs=await preferences();const jobs=await list<Job>('jobs');for(const j of jobs)if(!active.has(j.id)&&['downloading','uploading'].includes(j.state)&&Date.now()-j.updatedAt>35000){
  const recovered=await updateJob(j.id,current=>current.updatedAt===j.updatedAt&&current.state===j.state&&current.attemptId===j.attemptId
   ? {...current,attemptId:null,state:'queued',updatedAt:Date.now()} : undefined);
  if(recovered)Object.assign(j,recovered);
 }
 const available=Math.max(0,Math.min(3,prefs.concurrency)-active.size);const ready=jobs.filter(j=>j.state==='queued'&&j.nextAttemptAt<=Date.now()&&!active.has(j.id)).sort((a,b)=>a.createdAt-b.createdAt).slice(0,available);
 for(const j of ready)void run(j).catch(reportQueueError).finally(()=>{void drain().catch(reportQueueError);});
 const unfinished=jobs.filter(j=>!['done','cancelled'].includes(j.state)).length;await ext.action.setBadgeText({text:unfinished?String(unfinished):''});await ext.action.setBadgeBackgroundColor({color:'#2563eb'});
  }finally{
  draining=false;
  if(drainAgain){drainAgain=false;queueMicrotask(()=>{void drain().catch(reportQueueError);});}
 }
}

function reportQueueError(error: unknown): void {
 console.error('Unable to update the Capture queue.', error);
}
