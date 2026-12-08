import {scheduleDates} from './calendar.js';

// Query parameters are navigation hints only. The targets are provided by
// the authorized page; an absent or forbidden target never falls back to another hall.
export function readScheduleFocus(search,targets){
    const params=new URLSearchParams(search);
    if(!params.has('focus_date'))return null;
    const date=params.get('focus_date'),courtId=params.get('court')??'';
    const startText=params.get('focus_start'),endText=params.get('focus_end');
    if(!Array.isArray(targets)||!targets.some(t=>String(t.id)===courtId)||
        !/^\d{1,4}$/.test(startText??'')||!/^\d{1,4}$/.test(endText??''))return null;
    const start=Number(startText),end=Number(endText);
    if(start<0||start>=end||end>1440)return null;
    try{if(scheduleDates({from:date,to:date},1)[0]!==date)return null;}catch{return null;}
    return {courtId,date,start,end};
}
export function resolveScheduleFocus(model,focus){
    if(!focus||!model||!Number.isInteger(model.step)||model.step<1||
        model.dates.length!==1||model.dates[0]!==focus.date)return null;
    const day=model.days.get(focus.date);
    if(!day)return null;
    // Never round a historical interval into a larger editable range.
    if(focus.start%model.step||focus.end%model.step)return null;
    const slots=[];
    for(let start=focus.start;start<focus.end;start+=model.step){
        const slot=day.slots.get(start);
        if(!slot||slot.date!==focus.date||slot.start!==start||slot.end!==start+model.step)return null;
        slots.push(slot);
    }
    return slots.length?{first:slots[0],last:slots.at(-1),selection:{day:focus.date,fromDay:focus.date,toDay:focus.date,start:focus.start,end:focus.end}}:null;
}
