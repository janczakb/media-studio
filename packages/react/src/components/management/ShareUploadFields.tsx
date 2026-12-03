import {Autocomplete, Description, EmptyState, Header, Label, ListBox, ListLayout, NumberField, SearchField, Tag, TagGroup, Virtualizer, useFilter} from '@heroui/react';
import {useStudioLocalization} from '../../workspace-i18n';
import {useManagementMessages} from './shared';

export const MAX_SHARE_UPLOAD_MIB=1048576;

const extensionSections=[
  ['image','images'],['video','videos'],['audio','audio'],['document','documents'],
  ['spreadsheet','spreadsheets'],['presentation','presentations'],['archive','archives'],
  ['font','fonts'],['code','codeFiles'],['other','otherFiles'],
] as const;
const extensionListLayout={rowSize:32,headingSize:30,gap:2};

export function UploadSizeStepper({value,onChange,disabled}:{value:number|null;onChange:(value:number|null)=>void;disabled:boolean}) {
  const t=useManagementMessages();
  return <NumberField fullWidth variant="secondary" className="fms-share-size-stepper" minValue={1} maxValue={MAX_SHARE_UPLOAD_MIB}
    step={1} value={value??NaN} onChange={next=>onChange(Number.isNaN(next)?null:next)} isDisabled={disabled}>
    <Label>{t.uploadMaxFileSize}</Label>
    <NumberField.Group>
      <NumberField.DecrementButton/>
      <NumberField.Input placeholder={t.uploadInherited}/>
      <NumberField.IncrementButton/>
    </NumberField.Group>
    <Description>{t.uploadMaxFileHint}</Description>
  </NumberField>;
}

export function UploadExtensionsPicker({extensions,categories,value,onChange,disabled,portal,unavailable}:{
  extensions:readonly string[];categories:Readonly<Record<string,string>>|undefined;value:string[];onChange:(value:string[])=>void;disabled:boolean;portal:HTMLElement;unavailable:boolean;
}) {
  const t=useManagementMessages(), {contains}=useFilter({sensitivity:'base'});
  const {messages}=useStudioLocalization();
  const choices=new Set(extensions);
  const disallowed=value.filter(extension=>!choices.has(extension));
  const groups=new Map(extensionSections.map(([id])=>[id,[] as string[]]));
  for(const extension of extensions) {
    const category=categories?.[extension];
    const group=extensionSections.find(([id])=>id===category)?.[0]??'other';
    groups.get(group)?.push(extension);
  }

  return <Autocomplete fullWidth variant="secondary" className="fms-share-extensions" selectionMode="multiple"
    placeholder={unavailable?t.uploadTypesUnavailable:t.uploadInheritedTypes} isDisabled={disabled} value={value} onChange={keys=>{
      const selected=Array.isArray(keys)?keys.map(String):[];
      onChange([...new Set([...selected.filter(extension=>choices.has(extension)),...disallowed])]);
    }}>
    <Label>{t.uploadAcceptedTypes}</Label>
    <Autocomplete.Trigger>
      <Autocomplete.Value>{({defaultChildren})=>value.length===0?defaultChildren:
        <TagGroup aria-label={t.uploadAcceptedTypes} size="sm" variant="surface" onRemove={keys=>onChange(value.filter(extension=>!keys.has(extension)))}>
          <TagGroup.List>{value.map(extension=><Tag key={extension} id={extension} textValue={extension}>
            <span>.{extension}</span><Tag.RemoveButton/>
          </Tag>)}</TagGroup.List>
        </TagGroup>}
      </Autocomplete.Value>
      <Autocomplete.Indicator/>
    </Autocomplete.Trigger>
    <Description>{unavailable?t.uploadTypesUnavailable:t.uploadAcceptedTypesHint}</Description>
    {!disabled&&disallowed.length>0&&<p role="alert" className="fms-error">{t.uploadRetiredTypes}</p>}
    <Autocomplete.Popover UNSTABLE_portalContainer={portal} className="fms-share-extensions-popover"
      placement="top start" offset={6} containerPadding={12}>
      <Autocomplete.Filter filter={contains}>
        <SearchField autoFocus aria-label={t.uploadSearchTypes} variant="secondary">
          <SearchField.Group><SearchField.SearchIcon/><SearchField.Input placeholder={t.uploadSearchTypes}/><SearchField.ClearButton/></SearchField.Group>
        </SearchField>
        <Virtualizer layout={ListLayout} layoutOptions={extensionListLayout}>
          <ListBox renderEmptyState={()=><EmptyState>{t.uploadNoTypes}</EmptyState>}>
            {extensionSections.map(([id,label])=>{
              const items=groups.get(id);
              return items?.length?<ListBox.Section key={id} id={id}>
                <Header>{messages[label]}</Header>
                {items.map(extension=><ListBox.Item key={extension} id={extension} textValue={'.'+extension}>
                  .{extension}<ListBox.ItemIndicator/>
                </ListBox.Item>)}
              </ListBox.Section>:null;
            })}
          </ListBox>
        </Virtualizer>
      </Autocomplete.Filter>
    </Autocomplete.Popover>
  </Autocomplete>;
}
