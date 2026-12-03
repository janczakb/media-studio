import {Button,Calendar,DateField,DatePicker,Description,Label} from '@heroui/react';
import {Calendar03Icon,XIcon} from '@hugeicons/core-free-icons';
import {fromDate,now} from '@internationalized/date';
import {Icon} from '../../ui';
import {useStudioLocalization} from '../../workspace-i18n';
import {useStudioHourCycle,useStudioTimeZone} from '../layout/TimePreferences';

export function DateTimePicker({label,value,onChange,portal,description,disabled=false,required=false}:{
  label:string;
  value:string|null;
  onChange:(value:string|null)=>void;
  portal:HTMLElement|null;
  description?:string;
  disabled?:boolean;
  required?:boolean;
}) {
  const {messages}=useStudioLocalization();
  const zone=useStudioTimeZone();
  const hourCycle=useStudioHourCycle();
  const instant=value?Date.parse(value):NaN;
  const date=Number.isFinite(instant)?fromDate(new Date(instant),zone):null;

  return <DatePicker className="fms-date-time-picker" value={date} placeholderValue={now(zone).set({second:0,millisecond:0})}
    granularity="minute" hideTimeZone shouldForceLeadingZeros isDisabled={disabled} isRequired={required}
    {...(hourCycle?{hourCycle}:{})}
    onChange={next=>onChange(next?.toDate().getTime()===instant?value:next?.toAbsoluteString()??null)}>
    <Label>{label}</Label>
    <DateField.Group variant="secondary">
      <DateField.Input>{segment=><DateField.Segment segment={segment}/>}</DateField.Input>
      <DateField.Suffix>
        {value&&<Button slot={null} type="button" isIconOnly size="sm" variant="ghost" isDisabled={disabled}
          aria-label={messages.clearDate} onPress={()=>onChange(null)}><Icon icon={XIcon} size={16}/></Button>}
        <DatePicker.Trigger aria-label={messages.chooseDate}>
          <DatePicker.TriggerIndicator><Icon icon={Calendar03Icon} size={18}/></DatePicker.TriggerIndicator>
        </DatePicker.Trigger>
      </DateField.Suffix>
    </DateField.Group>
    {description&&<Description>{description}</Description>}
    <DatePicker.Popover placement="bottom end" {...(portal?{UNSTABLE_portalContainer:portal}:{})}>
      <Calendar aria-label={label}>
        <Calendar.Header>
          <Calendar.YearPickerTrigger>
            <Calendar.YearPickerTriggerHeading/>
            <Calendar.YearPickerTriggerIndicator/>
          </Calendar.YearPickerTrigger>
          <Calendar.NavButton slot="previous"/>
          <Calendar.NavButton slot="next"/>
        </Calendar.Header>
        <Calendar.Grid>
          <Calendar.GridHeader>{day=><Calendar.HeaderCell>{day}</Calendar.HeaderCell>}</Calendar.GridHeader>
          <Calendar.GridBody>{day=><Calendar.Cell date={day}/>}</Calendar.GridBody>
        </Calendar.Grid>
        <Calendar.YearPickerGrid>
          <Calendar.YearPickerGridBody>{({year})=><Calendar.YearPickerCell year={year}/>}</Calendar.YearPickerGridBody>
        </Calendar.YearPickerGrid>
      </Calendar>
    </DatePicker.Popover>
  </DatePicker>;
}
