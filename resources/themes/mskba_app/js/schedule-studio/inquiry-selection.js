import {clockMinutes,isScheduleDate} from './calendar.js';

const fresh=(day,slot)=>day.freshness_mode==='interval'?slot.stale===false:!day.stale&&!['failed','updating'].includes(day.refresh_state);

// Only derive a non-occupying inquiry from a current, explicit, contiguous selection.
export function inquiryPayload(day,indexes){
    if(!day?.booking_enabled||day.price_preview_only||!Array.isArray(day.slots)||!Array.isArray(indexes)||!indexes.length
        ||!Number.isInteger(day.step_minutes)||day.step_minutes<1||1440%day.step_minutes||
        !Number.isInteger(day.minimum_minutes)||!Number.isInteger(day.maximum_minutes)||
        day.minimum_minutes<1||day.maximum_minutes>1440||day.maximum_minutes<day.minimum_minutes
        ||!isScheduleDate(day.date)||!Number.isSafeInteger(Number(day.venue_court_id))||Number(day.venue_court_id)<1)return null;
    const duration=indexes.length*day.step_minutes;
    if(duration<day.minimum_minutes||duration>day.maximum_minutes)return null;
    let previousEnd=null,first=null,requiresInquiry=false;
    for(const [i,index] of indexes.entries()){
        if(!Number.isInteger(index)||(i>0&&index!==indexes[i-1]+1))return null;
        const slot=day.slots[index];
        if(!slot||!['available','requestable','unknown'].includes(slot.status))return null;
        const confirmed=slot.status==='available'&&slot.selectable===true&&fresh(day,slot);
        if(!confirmed&&slot.inquiry_allowed!==true)return null;
        requiresInquiry ||= !confirmed || day.occupancy_requires_confirmation===true;
        let start,end;
        try{
            start=clockMinutes(slot.starts_at);
            end=slot.ends_at==='00:00'&&start>0?1440:clockMinutes(slot.ends_at);
        }catch{return null;}
        if(start>=1440||end>1440||start%day.step_minutes||end-start!==day.step_minutes||(previousEnd!==null&&start!==previousEnd))return null;
        if(first===null)first=slot.starts_at;
        previousEnd=end;
    }
    if(!requiresInquiry)return null;
    return {venue_court_id:String(day.venue_court_id),starts_at:day.date+'T'+first,duration_minutes:String(duration),scope:'whole'};
}

export function sameOriginUrl(value,base){
    if(typeof value!=='string'||!value.trim())return null;
    try{
        const url=new URL(value,base);
        return ['http:','https:'].includes(url.protocol)&&url.origin===new URL(base).origin&&!url.username&&!url.password?url:null;
    }catch{return null;}
}

export function publicContactLink(contact){
    if(typeof contact?.href!=='string'||typeof contact?.value!=='string'||!contact.value.trim())return null;
    // The server already normalized and authorized the value. Do not accept
    // other URL schemes or extra mailto headers in a display-only contact.
    if(!/^(?:mailto:[^\s?#]+|tel:\+?[0-9]+)$/.test(contact.href))return null;
    return {href:contact.href,value:contact.value};
}
