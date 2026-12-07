import {clockMinutes} from './calendar.js';

const clock=minute=>String(Math.floor(minute/60)).padStart(2,'0')+':'+String(minute%60).padStart(2,'0');
export const quoteSlotAllowed=slot=>!!slot&&['available','requestable','unknown'].includes(slot.status)
    &&(slot.selectable===true||slot.inquiryAllowed===true);

// Work only with the latest projected day, not with a clicked object's claims.
export function toggleQuoteSlot(day, selected, minute) {
    const slot=day?.slots.get(minute);
    if(!day?.bookingEnabled||!quoteSlotAllowed(slot)||!Number.isInteger(day.step)||day.step<1||!Number.isInteger(day.maximum)||day.maximum<day.step)return selected;
    const current=selected.filter(start=>quoteSlotAllowed(day.slots.get(start))).sort((a,b)=>a-b);
    if(current.includes(minute)){
        if(current.length===1)return [];
        if(minute===current[0])return current.slice(1);
        if(minute===current.at(-1))return current.slice(0,-1);
        return [minute];
    }
    const next=minute===current[0]-day.step?[minute,...current]:minute===current.at(-1)+day.step?[...current,minute]:[minute];
    return next.length*day.step<=day.maximum?next:[minute];
}
export function quoteSelection(day, selected) {
    if(!day?.bookingEnabled||!Number.isInteger(day.step)||day.step<1||!Number.isInteger(day.minimum)||!Number.isInteger(day.maximum)||day.minimum<1||day.maximum<day.minimum||!selected.length)return null;
    const starts=[...selected].sort((a,b)=>a-b);
    if(starts.length*day.step<day.minimum||starts.length*day.step>day.maximum)return null;
    const slots=starts.map(start=>day.slots.get(start));
    if(slots.some((slot,i)=>!quoteSlotAllowed(slot)||slot.date!==day.date||slot.start!==starts[i]||slot.end-slot.start!==day.step||(i>0&&slots[i-1].end!==slot.start)))return null;
    const inquiry=slots.some(slot=>slot.status!=='available'||slot.selectable!==true);
    if(inquiry&&slots.some(slot=>slot.selectable!==true&&slot.inquiryAllowed!==true))return null;
    const start=clock(starts[0]);
    if(clockMinutes(start)>=1440)return null;
    return {courtId:String(day.courtId),date:day.date,startsAt:day.date+'T'+start,duration:starts.length*day.step,inquiry};
}
