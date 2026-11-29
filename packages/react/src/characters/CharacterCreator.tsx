import type {CharacterMessages} from './messages';
import {useEffect,useLayoutEffect,useRef,useState,type ReactNode} from 'react';
import {Button,Slider,Tabs} from '@heroui/react';
import {Character} from './Character';
import {accessories,hairstyles,brows,characterOutline,defaultCharacter,eyes,mouths,normalizeCharacter,shapes,states,type CharacterConfig,type CharacterState} from './model';

const palette=['#b9d8fb','#bce6d0','#fbd7b2','#f7b9bb','#d7c4f5','#f5e592','#c4e4eb','#d9dce5','#f0c8df','#9eaced','#f3ac92','#97c4b3'];
const accessoryOptions=accessories.filter(option=>option!=='leaf');
const hairOptions=hairstyles.filter(option=>option!=='orbit');
const hairColors=['#172739','#513829','#95613d','#dbad64','#eee0c7','#e3456c','#7548ed','#087f8c','#f26b21','#1769e0','#d527b7','#21a36d'];
const faceColors=['#172739','#302a42','#3b2c23','#ffffff'];
type Props={value:CharacterConfig;onChange:(value:CharacterConfig)=>void;onSave?:(value:CharacterConfig)=>void;label?:string;embedded?:boolean;footer?:ReactNode;messages:CharacterMessages};
export function CharacterCreator({value,onChange,onSave,label,embedded=false,footer,messages:t}:Props){
 const [tab,setTab]=useState('body'),[bodyTab,setBodyTab]=useState('shape'),[state,setState]=useState<CharacterState>('idle'),[saved,setSaved]=useState(false);
 const c=normalizeCharacter(value);
 const optionsRef=useRef<HTMLDivElement>(null);
 useLayoutEffect(()=>{if(optionsRef.current)optionsRef.current.scrollTop=0;},[tab,bodyTab]);
 const timer=useRef<ReturnType<typeof setTimeout>|null>(null);
 useEffect(()=>()=>{if(timer.current)clearTimeout(timer.current);},[]);
 function preview(next:CharacterState){if(timer.current)clearTimeout(timer.current);setState(next);if(['greeting','success','surprised','uncertain','error'].includes(next))timer.current=setTimeout(()=>setState('idle'),3000);}
 function sequence(){if(timer.current)clearTimeout(timer.current);setState('thinking');timer.current=setTimeout(()=>{setState('success');timer.current=setTimeout(()=>setState('idle'),2600);},2500);}

 function change(patch:Partial<CharacterConfig>){setSaved(false);onChange(normalizeCharacter({...c,...patch}));}
 const groupLabels = {shape:t.characterSilhouette,eyes:t.characterEyes,brows:t.characterBrows,mouth:t.characterMouth,accessory:t.characterAccessory,hair:t.characterHair,personality:t.characterPersonality};
 const optionLabel=(value:string)=>t[('characterOption'+value.charAt(0).toUpperCase()+value.slice(1)) as keyof CharacterMessages];
 const choices=<K extends keyof typeof groupLabels>(key:K,items:readonly CharacterConfig[K][],render?:(value:CharacterConfig[K])=>ReactNode)=><div className="fc-choices" role="group" aria-label={groupLabels[key]}>{items.map(item=><Button key={String(item)} variant={c[key]===item?'secondary':'ghost'} aria-pressed={c[key]===item} aria-label={optionLabel(item)} onPress={()=>change({[key]:item})}>{render?render(item):optionLabel(item)}</Button>)}</div>;
 const colors=(key:'color'|'hairColor'|'ink',label:string,options:readonly string[])=><div className="fc-choices fc-colors" role="group" aria-label={label}>
   {options.map(color=><Button key={color} variant="ghost" aria-pressed={c[key]===color}
     aria-label={t.characterColorValue.replace('{color}',color)} onPress={()=>change({[key]:color})}>
     <span className="fc-color-fill" style={{backgroundColor:color}} aria-hidden="true"/>
   </Button>)}
 </div>;
 const range=(key:'eyeSize'|'eyeSpacing'|'faceY'|'intensity',title:string,min:number,max:number,step:number)=><div className="fc-range"><span>{title}</span><Slider aria-label={title} minValue={min} maxValue={max} step={step} value={c[key]} onChange={v=>change({[key]:Number(v)})}><Slider.Track><Slider.Fill/><Slider.Thumb/></Slider.Track></Slider></div>;
 return <main className={'fc-creator'+(embedded?' is-embedded':'')}>
 {!embedded&&<header className="fc-header"><a href="/" aria-label={t.characterBack}>FLEX<span> / {t.characterCharacters}</span></a><span>{t.characterTagline}</span></header>}
 <div className="fc-layout">
 <section className="fc-stage" aria-label={t.characterPreview}><div className="fc-heading"><p>{t.characterMeet}</p><h1>{label??t.characterDefaultName}</h1><span>{t.characterIntro}</span></div>
 <div className="fc-hero"><Character config={c} state={state} size={340}/></div>
 {!embedded&&<><div className="fc-states" role="group" aria-label={t.characterAnimations}>{states.map(s=><Button size="sm" key={s} variant={state===s?'secondary':'ghost'} aria-pressed={state===s} onPress={()=>preview(s)}>{optionLabel(s)}</Button>)}<Button size="sm" variant="ghost" onPress={sequence}>{t.characterTryTask}</Button></div>
 <div className="fc-small"><span>{t.characterSizes}</span><div>{[24,32,48].map(size=><div key={size}><Character config={c} size={size} animate={false}/><small>{size}px</small></div>)}</div><div className="fc-agentbar"><Character config={c} size={28} state={state}/><span>{t.characterAsk}</span><span>↗</span></div></div>
 </>}
 </section>
 <section className="fc-settings" aria-label={t.characterAppearance}>
 <div className="fc-panel-title"><h2>{t.characterCustomize}</h2><Button size="sm" variant="ghost" onPress={()=>change(defaultCharacter)}>{t.characterReset}</Button></div>
 <Tabs className="fc-category-tabs" variant="secondary" selectedKey={tab} onSelectionChange={k=>setTab(String(k))}>
   <Tabs.ListContainer><Tabs.List aria-label={t.characterCategory}>
     {[['body',t.characterBody],['face',t.characterFace],['details',t.characterDetails],['motion',t.characterMotion]].map(([id,text])=><Tabs.Tab id={id!} key={id}>{text}<Tabs.Indicator/></Tabs.Tab>)}
   </Tabs.List></Tabs.ListContainer>
 </Tabs>
 {tab==='body'&&<Tabs className="fc-body-tabs" variant="primary" selectedKey={bodyTab} onSelectionChange={k=>setBodyTab(String(k))}>
   <Tabs.ListContainer><Tabs.List aria-label={t.characterBody}>
     {[['color',t.characterColor],['shape',t.characterShape],['cheeks',t.characterCheeks]].map(([id,text])=><Tabs.Tab id={id!} key={id}>{text}<Tabs.Indicator/></Tabs.Tab>)}
   </Tabs.List></Tabs.ListContainer>
 </Tabs>}
 <div className="fc-options" ref={optionsRef}>
 {tab==='body'&&bodyTab==='shape'&&choices('shape',shapes,item=><svg className="fc-shape-glyph" viewBox="0 0 200 200" aria-hidden="true"><path d={characterOutline(item)} fill="currentColor"/></svg>)}
 {tab==='body'&&bodyTab==='color'&&colors('color',t.characterBodyColor,palette)}
 {tab==='body'&&bodyTab==='cheeks'&&<div className="fc-choices" role="group" aria-label={t.characterCheeks}>
   {[false,true].map(cheeks=><Button key={String(cheeks)} variant="ghost" aria-pressed={c.cheeks===cheeks} onPress={()=>change({cheeks})}>
     <Character config={{...c,cheeks}} size={54} animate={false}/>
     <small>{cheeks?t.characterBlush:t.characterClean}</small>
   </Button>)}
 </div>}
 {tab==='face'&&<>
   <h3>{t.characterEyes}</h3>
   {choices('eyes',eyes,item=><><Character config={{...c,eyes:item,brows:'none',mouth:'soft',accessory:'none'}} size={52} animate={false}/><small>{optionLabel(item)}</small></>)}
   <h3>{t.characterBrows}</h3>{choices('brows',brows)}
   <h3>{t.characterMouth}</h3>{choices('mouth',mouths)}
   {range('eyeSize',t.characterEyeSize,.7,1.3,.05)}
   {range('eyeSpacing',t.characterEyeSpacing,18,36,1)}
   {range('faceY',t.characterFacePosition,-12,12,1)}
 </>}
 {tab==='details'&&<>
   <h3>{t.characterAccessory}</h3>
   {choices('accessory',accessoryOptions,item=><><Character config={{...c,accessory:item}} size={58} animate={false}/><small>{optionLabel(item)}</small></>)}
   <h3>{t.characterHair}</h3>
   {choices('hair',hairOptions,item=><><Character config={{...c,hair:item,accessory:'none'}} size={58} animate={false}/><small>{optionLabel(item)}</small></>)}
   {c.hair!=='none'&&<><h3>{t.characterHairColor}</h3>{colors('hairColor',t.characterHairColor,hairColors)}</>}
   <h3>{t.characterFaceColor}</h3>{colors('ink',t.characterFaceColor,faceColors)}
   <p className="fc-hint">{t.characterDetailsHint}</p>
 </>}
 {tab==='motion'&&<><h3>{t.characterPersonality}</h3>{choices('personality',['calm','curious','energetic'])}<h3>{t.characterFollow}</h3><div className="fc-choices"><Button variant={c.trackPointer?'secondary':'ghost'} aria-pressed={c.trackPointer} onPress={()=>change({trackPointer:!c.trackPointer})}>{c.trackPointer?t.characterFollowing:t.characterOff}</Button></div>{range('intensity',t.characterMovement,0,1.5,.1)}<p className="fc-hint">{t.characterMotionHint}</p></>}
 </div>{footer}{!embedded&&<footer className="fc-footer"><span role="status">{saved?t.characterSaved:t.characterLive}</span><Button onPress={()=>{onSave?.(c);setSaved(true);}}>{t.characterSave}</Button></footer>}
 </section></div></main>;
}
